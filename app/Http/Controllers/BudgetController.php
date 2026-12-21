<?php

namespace App\Http\Controllers;

use App\Models\Budget;
use App\Models\Category;
use App\Models\Ledger;
use App\Services\ActivityLogService;
use App\Services\BudgetService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class BudgetController extends Controller
{
    public function __construct(
        protected BudgetService $budgetService
    ) {}

    /**
     * 获取指定账本在某月的预算执行汇总。
     * GET /api/ledgers/{id}/budgets?month=YYYY-MM
     */
    public function index(Request $request, $id)
    {
        [$ledger, $err] = $this->resolveLedger($id, false);
        if ($err !== null) {
            return $err;
        }

        $data = $request->validate([
            'month' => ['sometimes', 'date_format:Y-m'],
        ]);
        $month = $data['month'] ?? Carbon::today()->format('Y-m');

        return response()->json([
            'code' => 200,
            'message' => 'success',
            'data' => $this->budgetService->summarizeMonth($ledger, $month),
        ]);
    }

    /**
     * 新增或更新月度总预算 / 一级支出分类预算（仅所有者或管理员可操作）。
     * POST /api/ledgers/{id}/budgets
     */
    public function upsert(Request $request, $id)
    {
        [$ledger, $err] = $this->resolveLedger($id, true);
        if ($err !== null) {
            return $err;
        }

        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'amount' => ['required', 'numeric', 'min:1', 'max:99999999'],
            'alert_threshold' => ['sometimes', 'integer', 'min:50', 'max:100'],
        ]);

        $categoryId = $data['category_id'] ?? null;
        if ($categoryId !== null) {
            $category = Category::find($categoryId);
            if (! $category || $category->parent_id !== null || $category->type !== 'expense') {
                return $this->fail(422, '分类预算仅支持一级支出大类');
            }
            $scopeKey = 'cat:' . $category->id;
        } else {
            $scopeKey = 'total';
        }

        Budget::updateOrCreate(
            [
                'ledger_id' => $ledger->id,
                'month' => $data['month'],
                'scope_key' => $scopeKey,
            ],
            [
                'category_id' => $categoryId,
                'amount' => round((float) $data['amount'], 2),
                'alert_threshold' => (int) ($data['alert_threshold'] ?? 80),
                'created_by' => auth()->id(),
            ]
        );

        $this->budgetService->checkAndNotify($ledger, $data['month']);

        $scopeDesc = $categoryId === null ? '月度总预算' : ('分类预算 #' . $categoryId);
        ActivityLogService::record(
            $ledger->id,
            'budget.upsert',
            sprintf('设置 %s %s 为 ¥%s（警戒 %d%%）', $data['month'], $scopeDesc, number_format((float) $data['amount'], 2, '.', ''), (int) ($data['alert_threshold'] ?? 80)),
            'budget',
            null,
            ['month' => $data['month'], 'category_id' => $categoryId]
        );

        return response()->json([
            'code' => 200,
            'message' => '预算配置已保存',
            'data' => $this->budgetService->summarizeMonth($ledger, $data['month']),
        ]);
    }

    /**
     * 删除某条预算配置（仅所有者或管理员可操作）。
     * DELETE /api/ledgers/{id}/budgets/{budgetId}
     */
    public function destroy($id, $budgetId)
    {
        [$ledger, $err] = $this->resolveLedger($id, true);
        if ($err !== null) {
            return $err;
        }

        $budget = Budget::query()
            ->where('ledger_id', $ledger->id)
            ->find($budgetId);

        if (! $budget) {
            return $this->fail(404, '预算配置不存在');
        }

        $month = $budget->month;
        $scopeDesc = $budget->category_id === null ? '月度总预算' : ('分类预算 #' . $budget->category_id);
        $budget->delete();

        ActivityLogService::record(
            $ledger->id,
            'budget.delete',
            "删除 {$month} {$scopeDesc}（原额度 ¥" . number_format((float) $budget->amount, 2, '.', '') . '）',
            'budget',
            (int) $budgetId
        );

        return response()->json([
            'code' => 200,
            'message' => '已删除预算配置',
            'data' => $this->budgetService->summarizeMonth($ledger, $month),
        ]);
    }

    /**
     * @return array{0: ?Ledger, 1: mixed}
     */
    private function resolveLedger($id, bool $requireManager): array
    {
        $ledger = Ledger::find($id);
        if (! $ledger) {
            return [null, $this->fail(404, '账本不存在')];
        }

        $userId = auth()->id();
        $isMember = $ledger->owner_id === $userId || $ledger->hasMember($userId);
        if (! $isMember) {
            return [null, $this->fail(403, '你不是该账本成员，无权访问')];
        }

        if ($requireManager) {
            $isManager = $ledger->owner_id === $userId
                || in_array($ledger->roleOf($userId), ['owner', 'admin'], true);
            if (! $isManager) {
                return [null, $this->fail(403, '只有账本所有者或管理员可以配置预算')];
            }
        }

        return [$ledger, null];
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
