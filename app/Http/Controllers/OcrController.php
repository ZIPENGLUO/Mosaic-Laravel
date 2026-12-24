<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Attachment;
use App\Models\Category;
use App\Models\Ledger;
use App\Models\Transaction;
use App\Services\ActivityLogService;
use App\Services\BudgetService;
use App\Services\Ocr\ReceiptParsePipeline;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class OcrController extends Controller
{
    public function __construct(
        protected ReceiptParsePipeline $pipeline
    ) {}

    /**
     * 获取当前账本待确认的 OCR 草稿列表及统计指标。
     * GET /api/ledgers/{id}/ocr/drafts
     */
    public function drafts($id)
    {
        [$ledger, $err] = $this->resolveLedgerMember($id);
        if ($err !== null) {
            return $err;
        }

        $drafts = Attachment::query()
            ->where('ledger_id', $ledger->id)
            ->whereNull('transaction_id')
            ->with('uploader:id,name,avatar')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Attachment $item) => $this->formatAttachment($item))
            ->values();

        $pendingCount = Attachment::query()
            ->where('ledger_id', $ledger->id)
            ->whereNull('transaction_id')
            ->whereIn('ocr_status', ['pending', 'processing', 'completed', 'failed'])
            ->count();

        $completedDraftCount = Attachment::query()
            ->where('ledger_id', $ledger->id)
            ->whereNull('transaction_id')
            ->where('ocr_status', 'completed')
            ->count();

        $failedDraftCount = Attachment::query()
            ->where('ledger_id', $ledger->id)
            ->whereNull('transaction_id')
            ->where('ocr_status', 'failed')
            ->count();

        $confirmedTodayCount = Attachment::query()
            ->where('ledger_id', $ledger->id)
            ->whereNotNull('transaction_id')
            ->whereDate('updated_at', Carbon::today('Asia/Shanghai'))
            ->count();

        $confirmedTotalCount = Attachment::query()
            ->where('ledger_id', $ledger->id)
            ->whereNotNull('transaction_id')
            ->count();

        return response()->json([
            'code' => 200,
            'message' => 'success',
            'data' => [
                'drafts' => $drafts,
                'stats' => [
                    'pending_count' => $pendingCount,
                    'completed_draft_count' => $completedDraftCount,
                    'failed_draft_count' => $failedDraftCount,
                    'confirmed_today_count' => $confirmedTodayCount,
                    'confirmed_total_count' => $confirmedTotalCount,
                ],
            ],
        ]);
    }

    /**
     * 上传票据图片（或前端已渲染为 PNG 的电子发票），校验分辨率并执行 OCR+LLM 流水线。
     * POST /api/ledgers/{id}/ocr/upload
     */
    public function upload(Request $request, $id)
    {
        [$ledger, $err] = $this->resolveLedgerMember($id);
        if ($err !== null) {
            return $err;
        }

        $validated = $request->validate([
            'file' => 'required|file|mimes:jpg,jpeg,png,webp|max:10240',
            'force' => 'nullable|boolean',
            'original_hash' => 'nullable|string|size:64|regex:/^[a-fA-F0-9]{64}$/',
            'original_name' => 'nullable|string|max:255',
        ]);

        $uploadedFile = $request->file('file');
        $binary = file_get_contents($uploadedFile->getRealPath());
        if ($binary === false || $binary === '') {
            return $this->fail(422, '读取上传文件失败，请重试');
        }

        $imgInfo = @getimagesizefromstring($binary);
        if (! is_array($imgInfo) || ($imgInfo[0] ?? 0) < 100 || ($imgInfo[1] ?? 0) < 100) {
            return $this->fail(422, '票据图片分辨率过低（至少需要 100x100 像素），请上传清晰票据图片');
        }

        $fileHash = ! empty($validated['original_hash'])
            ? strtolower($validated['original_hash'])
            : hash('sha256', $binary);

        $force = $request->boolean('force');
        if (! $force) {
            $duplicate = Attachment::query()
                ->where('ledger_id', $ledger->id)
                ->where('file_hash', $fileHash)
                ->orderByDesc('id')
                ->first();

            if ($duplicate) {
                $isConfirmed = $duplicate->transaction_id !== null;
                $msg = $isConfirmed
                    ? '该票据已识别并入账（如确需重复入账，可点击"强制重新识别"）'
                    : '识别队列中已存在相同票据草稿（可直接使用或点击"强制重新识别"）';

                return response()->json([
                    'code' => 409,
                    'message' => $msg,
                    'data' => [
                        'duplicate_attachment' => $this->formatAttachment($duplicate),
                        'transaction_id' => $duplicate->transaction_id,
                        'already_confirmed' => $isConfirmed,
                    ],
                ], 409);
            }
        }

        $mimeType = $uploadedFile->getMimeType() ?: ($imgInfo['mime'] ?? 'image/png');
        $ext = strtolower($uploadedFile->getClientOriginalExtension() ?: match ($mimeType) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => 'png',
        });
        $originalName = trim((string) ($validated['original_name'] ?? $uploadedFile->getClientOriginalName() ?: ('receipt.' . $ext)));
        $storagePath = "receipts/{$ledger->id}/" . date('Ym') . '/' . Str::uuid()->toString() . '.' . $ext;

        Storage::disk('local')->put($storagePath, $binary);

        $attachment = Attachment::create([
            'ledger_id' => $ledger->id,
            'transaction_id' => null,
            'uploaded_by' => auth()->id(),
            'disk' => 'local',
            'path' => $storagePath,
            'original_name' => mb_substr($originalName, 0, 255),
            'mime_type' => $mimeType,
            'size' => strlen($binary),
            'file_hash' => $fileHash,
            'ocr_status' => 'processing',
            'ocr_result' => null,
            'ocr_error' => null,
        ]);

        $result = $this->pipeline->parse($binary, $mimeType, $attachment->original_name);
        $attachment->update([
            'ocr_status' => $result['ocr_status'],
            'ocr_error' => $result['ocr_error'],
            'ocr_result' => $result['ocr_result'],
        ]);
        $attachment->load('uploader:id,name,avatar');

        return response()->json([
            'code' => 200,
            'message' => $result['ocr_status'] === 'completed' ? '识别完成' : 'OCR 识别遇到异常，已保留草稿供手动核对',
            'data' => $this->formatAttachment($attachment),
        ]);
    }

    /**
     * 对尚未入账的草稿重新执行识别或重跑 LLM 结构化。
     * POST /api/ledgers/{id}/ocr/{attachmentId}/reparse
     */
    public function reparse(Request $request, $id, $attachmentId)
    {
        [$ledger, $err] = $this->resolveLedgerMember($id);
        if ($err !== null) {
            return $err;
        }

        $attachment = Attachment::query()
            ->where('ledger_id', $ledger->id)
            ->find($attachmentId);

        if (! $attachment) {
            return $this->fail(404, '票据附件不存在');
        }
        if ($attachment->transaction_id !== null) {
            return $this->fail(422, '该票据已确认入账，无法重新识别');
        }

        $binary = Storage::disk($attachment->disk)->exists($attachment->path)
            ? Storage::disk($attachment->disk)->get($attachment->path)
            : null;

        $existingResult = is_array($attachment->ocr_result) ? $attachment->ocr_result : [];
        $rawText = $request->boolean('force_vision') ? null : ($existingResult['raw_ocr'] ?? null);

        $attachment->update(['ocr_status' => 'processing', 'ocr_error' => null]);

        $result = $this->pipeline->reparse(
            $rawText,
            $binary,
            $attachment->mime_type ?: 'image/png',
            $attachment->original_name ?: 'receipt.png',
            $existingResult
        );

        $attachment->update([
            'ocr_status' => $result['ocr_status'],
            'ocr_error' => $result['ocr_error'],
            'ocr_result' => $result['ocr_result'],
        ]);
        $attachment->load('uploader:id,name,avatar');

        return response()->json([
            'code' => 200,
            'message' => $result['ocr_status'] === 'completed' ? '重新解析完成' : '重新解析失败，可手动核对入账',
            'data' => $this->formatAttachment($attachment),
        ]);
    }

    /**
     * 人工核对后确认入账，原子写入 Transaction(source=ocr) 并回写 Attachment.transaction_id。
     * POST /api/ledgers/{id}/ocr/{attachmentId}/confirm
     */
    public function confirm(Request $request, $id, $attachmentId)
    {
        [$ledger, $err] = $this->resolveLedgerMember($id);
        if ($err !== null) {
            return $err;
        }

        $data = $request->validate([
            'type' => 'required|in:income,expense',
            'amount' => 'required|numeric|min:0.01',
            'account_id' => 'required|integer|exists:accounts,id',
            'category_id' => 'required|integer|exists:categories,id',
            'occurred_at' => 'required|date',
            'merchant' => 'nullable|string|max:255',
            'note' => 'nullable|string',
            'force_duplicate' => 'sometimes|boolean',
        ]);

        $account = Account::find($data['account_id']);
        if (! $account || $account->user_id !== auth()->id()) {
            return $this->fail(422, '不能使用他人的支付账户');
        }

        $category = Category::find($data['category_id']);
        if (! $category || $category->parent_id === null) {
            return $this->fail(422, '请选择具体的子分类（不能选顶层大类）');
        }
        if ($category->type !== $data['type']) {
            return $this->fail(422, '分类的收支类型与记账类型不一致');
        }

        $occurredAt = Carbon::parse($data['occurred_at'])->format('Y-m-d H:i:s');
        $forceDuplicate = $request->boolean('force_duplicate');

        if (! $forceDuplicate) {
            $pendingAttachment = Attachment::query()
                ->where('ledger_id', $ledger->id)
                ->find($attachmentId);

            if (! $pendingAttachment) {
                return $this->fail(404, '票据附件不存在');
            }
            if ($pendingAttachment->transaction_id !== null) {
                return $this->fail(422, '该票据已确认入账，请勿重复提交');
            }

            $merchantTrimmed = trim((string) ($data['merchant'] ?? ''));
            $duplicateQuery = $ledger->transactions()
                ->whereDate('occurred_at', Carbon::parse($occurredAt)->toDateString())
                ->where('type', $data['type'])
                ->where('amount', round((float) $data['amount'], 2));

            if ($merchantTrimmed !== '') {
                $duplicateQuery->whereRaw('LOWER(TRIM(COALESCE(merchant, ""))) = ?', [mb_strtolower($merchantTrimmed)]);
            }

            $duplicates = $duplicateQuery
                ->with(['category:id,name', 'account:id,name', 'creator:id,name'])
                ->orderByDesc('occurred_at')
                ->limit(5)
                ->get();

            if ($duplicates->isNotEmpty()) {
                return response()->json([
                    'code' => 409,
                    'message' => '账本中已存在同日期、同金额' . ($merchantTrimmed !== '' ? '、同商户' : '') . '的流水，请核对是否重复入账',
                    'data' => [
                        'duplicate_transactions' => $duplicates->map(fn ($t) => [
                            'id' => $t->id,
                            'type' => $t->type,
                            'amount' => (float) $t->amount,
                            'occurred_at' => $t->occurred_at?->format('Y-m-d H:i:s'),
                            'merchant' => $t->merchant,
                            'category' => $t->category?->name,
                            'account' => $t->account?->name,
                            'creator' => $t->creator?->name,
                        ])->values(),
                    ],
                ], 409);
            }
        }

        $outcome = DB::transaction(function () use ($ledger, $attachmentId, $data, $occurredAt) {
            $attachment = Attachment::query()
                ->where('ledger_id', $ledger->id)
                ->lockForUpdate()
                ->find($attachmentId);

            if (! $attachment) {
                return ['error' => $this->fail(404, '票据附件不存在')];
            }
            if ($attachment->transaction_id !== null) {
                return ['error' => $this->fail(422, '该票据已确认入账，请勿重复提交')];
            }

            $tx = Transaction::create([
                'ledger_id' => $ledger->id,
                'created_by' => auth()->id(),
                'type' => $data['type'],
                'amount' => round((float) $data['amount'], 2),
                'account_id' => $data['account_id'],
                'category_id' => $data['category_id'],
                'occurred_at' => $occurredAt,
                'merchant' => $data['merchant'] ?? null,
                'note' => $data['note'] ?? null,
                'source' => 'ocr',
            ]);

            $ocrResult = is_array($attachment->ocr_result) ? $attachment->ocr_result : [];
            $ocrResult['confirmed'] = [
                'type' => $data['type'],
                'amount' => round((float) $data['amount'], 2),
                'account_id' => (int) $data['account_id'],
                'category_id' => (int) $data['category_id'],
                'occurred_at' => $occurredAt,
                'merchant' => $data['merchant'] ?? null,
                'note' => $data['note'] ?? null,
            ];

            $attachment->update([
                'transaction_id' => $tx->id,
                'ocr_result' => $ocrResult,
            ]);

            return [
                'transaction' => $tx->load([
                    'account:id,name,type',
                    'category:id,name,parent_id,type',
                    'creator:id,name,avatar',
                    'attachments:id,transaction_id,original_name,mime_type,ocr_status',
                ]),
                'attachment' => $attachment->fresh(['uploader:id,name,avatar']),
            ];
        });

        if (isset($outcome['error'])) {
            return $outcome['error'];
        }

        if ($data['type'] === 'expense') {
            try {
                app(BudgetService::class)->checkAndNotify($ledger, Carbon::parse($occurredAt)->format('Y-m'));
            } catch (\Throwable $e) {
                Log::warning('Budget alert check failed after OCR confirm', ['ledger_id' => $ledger->id, 'error' => $e->getMessage()]);
            }
        }

        $confirmedTx = $outcome['transaction'];
        ActivityLogService::record(
            $ledger->id,
            'ocr.confirm',
            sprintf('OCR 票据核对入账 ¥%s（%s）', number_format((float) $confirmedTx->amount, 2, '.', ''), $confirmedTx->merchant ?: '票据记录'),
            'transaction',
            $confirmedTx->id
        );

        return response()->json([
            'code' => 200,
            'message' => '确认入账成功',
            'data' => [
                'transaction' => $outcome['transaction'],
                'attachment' => $this->formatAttachment($outcome['attachment']),
            ],
        ]);
    }

    /**
     * 丢弃/删除未确认入账的票据草稿并清理磁盘文件。
     * DELETE /api/ledgers/{id}/ocr/{attachmentId}
     */
    public function destroy($id, $attachmentId)
    {
        [$ledger, $err] = $this->resolveLedgerMember($id);
        if ($err !== null) {
            return $err;
        }

        $attachment = Attachment::query()
            ->where('ledger_id', $ledger->id)
            ->find($attachmentId);

        if (! $attachment) {
            return $this->fail(404, '票据附件不存在');
        }

        $userId = auth()->id();
        $canDelete = $attachment->uploaded_by === $userId
            || $ledger->owner_id === $userId
            || in_array($ledger->roleOf($userId), ['owner', 'admin'], true);

        if (! $canDelete) {
            return $this->fail(403, '无权删除他人上传的票据草稿');
        }

        if ($attachment->transaction_id !== null) {
            return $this->fail(422, '该附件已绑定账目流水，无法在此删除');
        }

        if ($attachment->path && Storage::disk($attachment->disk)->exists($attachment->path)) {
            Storage::disk($attachment->disk)->delete($attachment->path);
        }

        $attachment->delete();

        return response()->json([
            'code' => 200,
            'message' => '已删除票据草稿',
            'data' => null,
        ]);
    }

    /**
     * 鉴权后受控返回票据原图二进制流（供前端通过 Blob URL 安全预览）。
     * GET /api/ledgers/{id}/attachments/{attachmentId}/file
     */
    public function file($id, $attachmentId)
    {
        [$ledger, $err] = $this->resolveLedgerMember($id);
        if ($err !== null) {
            return $err;
        }

        $attachment = Attachment::query()->find($attachmentId);

        // 本账本自己的附件直接放行；共享团队账本里，成员授权同步的个人流水附件也可查看
        // （只读：能看到这条流水就能看它的票据原图；重新识别/删除仍严格限定本账本）
        $visible = $attachment && (
            (int) $attachment->ledger_id === (int) $ledger->id
            || ($attachment->transaction_id !== null
                && $ledger->effectiveTransactions()->whereKey($attachment->transaction_id)->exists())
        );

        if (! $visible) {
            return $this->fail(404, '票据附件不存在');
        }

        $disk = Storage::disk($attachment->disk);
        if (! $attachment->path || ! $disk->exists($attachment->path)) {
            return $this->fail(404, '票据文件已不存在');
        }

        $content = $disk->get($attachment->path);

        return response($content, 200, [
            'Content-Type' => $attachment->mime_type ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="' . rawurlencode($attachment->original_name ?: ('attachment-' . $attachment->id)) . '"',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * @return array{0: ?Ledger, 1: mixed}
     */
    private function resolveLedgerMember($id): array
    {
        $ledger = Ledger::find($id);
        if (! $ledger) {
            return [null, $this->fail(404, '账本不存在')];
        }

        $userId = auth()->id();
        if ($ledger->owner_id !== $userId && ! $ledger->hasMember($userId)) {
            return [null, $this->fail(403, '你不是该账本成员，无权访问')];
        }

        return [$ledger, null];
    }

    private function formatAttachment(Attachment $item): array
    {
        return [
            'id' => $item->id,
            'ledger_id' => $item->ledger_id,
            'transaction_id' => $item->transaction_id,
            'uploaded_by' => $item->uploaded_by,
            'uploader' => $item->relationLoaded('uploader') && $item->uploader ? [
                'id' => $item->uploader->id,
                'name' => $item->uploader->name,
                'avatar' => $item->uploader->avatar ?? null,
            ] : null,
            'original_name' => $item->original_name,
            'mime_type' => $item->mime_type,
            'size' => $item->size,
            'file_hash' => $item->file_hash,
            'ocr_status' => $item->ocr_status,
            'ocr_error' => $item->ocr_error,
            'ocr_result' => $item->ocr_result,
            'created_at' => $item->created_at?->toIso8601String(),
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];
    }

    private function fail(int $status, string $message)
    {
        return response()->json([
            'code' => $status,
            'message' => $message,
            'data' => null,
        ], $status);
    }
}
