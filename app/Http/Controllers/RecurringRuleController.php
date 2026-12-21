<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Category;
use App\Models\Ledger;
use App\Models\RecurringRule;
use App\Models\Transaction;
use App\Services\ActivityLogService;
use App\Services\RecurringTransactionService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class RecurringRuleController extends Controller
{
    public function __construct(
        protected RecurringTransactionService $service
    ) {}

    /**
     * 获取当前账本的所有周期性收支规则。
     * GET /api/ledgers/{id}/recurring-rules
     */
    public function index($id)
    {
        [$ledger, $err] = $this->resolveLedgerMember($id);
        if ($err !== null) {
            return $err;
        }

        $rules = RecurringRule::query()
            ->where('ledger_id', $ledger->id)
            ->with([
                'creator:id,name,avatar',
                'account:id,name,type',
                'category:id,name,parent_id,type',
            ])
            ->orderByDesc('is_active')
            ->orderByDesc('id')
            ->get()
            ->map(fn (RecurringRule $rule) => $this->formatRule($rule))
            ->values();

        return response()->json([
            'code' => 200,
            'message' => 'success',
            'data' => $rules,
        ]);
    }

    /**
     * 新建周期性收支规则。
     * POST /api/ledgers/{id}/recurring-rules
     */
    public function store(Request $request, $id)
    {
        [$ledger, $err] = $this->resolveLedgerMember($id);
        if ($err !== null) {
            return $err;
        }

        $data = $request->validate([
            'title' => 'required|string|max:120',
            'type' => 'required|in:income,expense',
            'amount' => 'required|numeric|min:0.01|max:99999999',
            'account_id' => 'required|integer|exists:accounts,id',
            'category_id' => 'required|integer|exists:categories,id',
            'frequency' => 'required|in:daily,weekly,monthly,yearly',
            'day_of_week' => 'nullable|integer|min:1|max:7',
            'day_of_month' => 'nullable|integer|min:1|max:31',
            'month_of_year' => 'nullable|integer|min:1|max:12',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'note' => 'nullable|string|max:500',
            'is_active' => 'sometimes|boolean',
        ]);

        $account = Account::find($data['account_id']);
        if (! $account || $account->user_id !== auth()->id()) {
            return $this->fail(422, '不能使用他人的支付账户');
        }

        $category = Category::find($data['category_id']);
        if (! $category || $category->parent_id === null) {
            return $this->fail(422, '请选择具体的二级分类（不能选顶层大类）');
        }
        if ($category->type !== $data['type']) {
            return $this->fail(422, '分类的收支类型与规则类型不一致');
        }

        $start = Carbon::parse($data['start_date']);
        $rule = RecurringRule::create([
            'ledger_id' => $ledger->id,
            'created_by' => auth()->id(),
            'account_id' => $account->id,
            'category_id' => $category->id,
            'title' => trim($data['title']),
            'type' => $data['type'],
            'amount' => round((float) $data['amount'], 2),
            'frequency' => $data['frequency'],
            'day_of_week' => $data['frequency'] === 'weekly' ? ($data['day_of_week'] ?? $start->dayOfWeekIso) : null,
            'day_of_month' => in_array($data['frequency'], ['monthly', 'yearly'], true) ? ($data['day_of_month'] ?? $start->day) : null,
            'month_of_year' => $data['frequency'] === 'yearly' ? ($data['month_of_year'] ?? $start->month) : null,
            'start_date' => $start->toDateString(),
            'end_date' => ! empty($data['end_date']) ? Carbon::parse($data['end_date'])->toDateString() : null,
            'note' => $data['note'] ?? null,
            'is_active' => $request->boolean('is_active', true),
        ]);

        $rule->load(['creator:id,name,avatar', 'account:id,name,type', 'category:id,name,parent_id,type']);

        ActivityLogService::record(
            $ledger->id,
            'recurring.create',
            sprintf('新建周期规则「%s」（¥%s）', $rule->title, number_format((float) $rule->amount, 2, '.', '')),
            'recurring_rule',
            $rule->id
        );

        return response()->json([
            'code' => 200,
            'message' => '周期性规则已创建',
            'data' => $this->formatRule($rule),
        ]);
    }

    /**
     * 修改周期性收支规则（创建人、账本所有者或管理员）。
     * PUT /api/ledgers/{id}/recurring-rules/{ruleId}
     */
    public function update(Request $request, $id, $ruleId)
    {
        [$ledger, $err] = $this->resolveLedgerMember($id);
        if ($err !== null) {
            return $err;
        }

        $rule = RecurringRule::query()->where('ledger_id', $ledger->id)->find($ruleId);
        if (! $rule) {
            return $this->fail(404, '周期规则不存在');
        }
        if (! $this->canModifyRule($rule, $ledger)) {
            return $this->fail(403, '无权修改他人的周期性规则');
        }

        $data = $request->validate([
            'title' => 'sometimes|required|string|max:120',
            'type' => 'sometimes|in:income,expense',
            'amount' => 'sometimes|numeric|min:0.01|max:99999999',
            'account_id' => 'sometimes|integer|exists:accounts,id',
            'category_id' => 'sometimes|integer|exists:categories,id',
            'frequency' => 'sometimes|in:daily,weekly,monthly,yearly',
            'day_of_week' => 'nullable|integer|min:1|max:7',
            'day_of_month' => 'nullable|integer|min:1|max:31',
            'month_of_year' => 'nullable|integer|min:1|max:12',
            'start_date' => 'sometimes|date',
            'end_date' => 'nullable|date',
            'note' => 'nullable|string|max:500',
            'is_active' => 'sometimes|boolean',
        ]);

        $newType = $data['type'] ?? $rule->type;
        $newFreq = $data['frequency'] ?? $rule->frequency;

        if (array_key_exists('account_id', $data)) {
            $account = Account::find($data['account_id']);
            if (! $account || $account->user_id !== auth()->id()) {
                return $this->fail(422, '不能使用他人的支付账户');
            }
        }

        $categoryId = $data['category_id'] ?? $rule->category_id;
        if ($categoryId !== null) {
            $category = Category::find($categoryId);
            if (! $category || $category->parent_id === null) {
                return $this->fail(422, '请选择具体的二级分类（不能选顶层大类）');
            }
            if ($category->type !== $newType) {
                return $this->fail(422, '分类的收支类型与规则类型不一致');
            }
        }

        $startDate = isset($data['start_date']) ? Carbon::parse($data['start_date']) : Carbon::parse($rule->start_date);
        if (! empty($data['end_date']) && Carbon::parse($data['end_date'])->lt($startDate)) {
            return $this->fail(422, '结束日期不能早于开始日期');
        }

        $updates = [];
        foreach (['title', 'type', 'account_id', 'category_id', 'frequency', 'note', 'is_active'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = is_string($data[$field]) && $field === 'title' ? trim($data[$field]) : $data[$field];
            }
        }
        if (array_key_exists('amount', $data)) {
            $updates['amount'] = round((float) $data['amount'], 2);
        }
        if (array_key_exists('start_date', $data)) {
            $updates['start_date'] = $startDate->toDateString();
        }
        if (array_key_exists('end_date', $data)) {
            $updates['end_date'] = $data['end_date'] ? Carbon::parse($data['end_date'])->toDateString() : null;
        }

        if (array_key_exists('frequency', $data) || array_key_exists('day_of_week', $data) || array_key_exists('day_of_month', $data) || array_key_exists('month_of_year', $data)) {
            $updates['day_of_week'] = $newFreq === 'weekly' ? ($data['day_of_week'] ?? $rule->day_of_week ?? $startDate->dayOfWeekIso) : null;
            $updates['day_of_month'] = in_array($newFreq, ['monthly', 'yearly'], true) ? ($data['day_of_month'] ?? $rule->day_of_month ?? $startDate->day) : null;
            $updates['month_of_year'] = $newFreq === 'yearly' ? ($data['month_of_year'] ?? $rule->month_of_year ?? $startDate->month) : null;
        }

        $rule->update($updates);
        $rule->load(['creator:id,name,avatar', 'account:id,name,type', 'category:id,name,parent_id,type']);

        ActivityLogService::record(
            $ledger->id,
            'recurring.update',
            sprintf('更新周期规则「%s」（¥%s）', $rule->title, number_format((float) $rule->amount, 2, '.', '')),
            'recurring_rule',
            $rule->id
        );

        return response()->json([
            'code' => 200,
            'message' => '周期性规则已更新',
            'data' => $this->formatRule($rule),
        ]);
    }

    /**
     * 删除周期性收支规则（已生成的历史流水保留）。
     * DELETE /api/ledgers/{id}/recurring-rules/{ruleId}
     */
    public function destroy($id, $ruleId)
    {
        [$ledger, $err] = $this->resolveLedgerMember($id);
        if ($err !== null) {
            return $err;
        }

        $rule = RecurringRule::query()->where('ledger_id', $ledger->id)->find($ruleId);
        if (! $rule) {
            return $this->fail(404, '周期规则不存在');
        }
        if (! $this->canModifyRule($rule, $ledger)) {
            return $this->fail(403, '无权删除他人的周期性规则');
        }

        $title = $rule->title;
        $rule->delete();

        ActivityLogService::record(
            $ledger->id,
            'recurring.delete',
            "删除周期规则「{$title}」",
            'recurring_rule',
            (int) $ruleId
        );

        return response()->json([
            'code' => 200,
            'message' => '周期性规则已删除（历史生成流水已保留）',
            'data' => null,
        ]);
    }

    /**
     * 手动触发执行当前周期（幂等防重，同一周期已生成则返回 409）。
     * POST /api/ledgers/{id}/recurring-rules/{ruleId}/run-now
     */
    public function runNow($id, $ruleId)
    {
        [$ledger, $err] = $this->resolveLedgerMember($id);
        if ($err !== null) {
            return $err;
        }

        $rule = RecurringRule::query()->where('ledger_id', $ledger->id)->with('ledger')->find($ruleId);
        if (! $rule) {
            return $this->fail(404, '周期规则不存在');
        }
        if (! $this->canModifyRule($rule, $ledger)) {
            return $this->fail(403, '无权手动执行他人的周期性规则');
        }

        $now = Carbon::now();
        $cycleKey = $this->service->computeCurrentCycleKey($rule, $now);
        $res = $this->service->executeRule($rule, $cycleKey, $now);

        if ($res['status'] === 'duplicate') {
            return response()->json([
                'code' => 409,
                'message' => "本周期（{$cycleKey}）已生成过入账流水，请勿重复生成",
                'data' => ['cycle_key' => $cycleKey],
            ], 409);
        }

        if ($res['status'] === 'skipped') {
            return $this->fail(422, $res['reason'] ?? '规则无法执行');
        }

        $rule->refresh()->load(['creator:id,name,avatar', 'account:id,name,type', 'category:id,name,parent_id,type']);

        return response()->json([
            'code' => 200,
            'message' => "已按周期 {$cycleKey} 自动记账成功",
            'data' => [
                'transaction' => $res['transaction']->load(['account:id,name,type', 'category:id,name,parent_id,type', 'creator:id,name,avatar']),
                'rule' => $this->formatRule($rule),
            ],
        ]);
    }

    private function formatRule(RecurringRule $rule): array
    {
        $cycleKey = $this->service->computeCurrentCycleKey($rule);
        $executedThisCycle = Transaction::withTrashed()
            ->where('recurring_rule_id', $rule->id)
            ->where('recurring_cycle_key', $cycleKey)
            ->exists();

        return [
            'id' => $rule->id,
            'ledger_id' => $rule->ledger_id,
            'created_by' => $rule->created_by,
            'account_id' => $rule->account_id,
            'category_id' => $rule->category_id,
            'title' => $rule->title,
            'type' => $rule->type,
            'amount' => (float) $rule->amount,
            'frequency' => $rule->frequency,
            'day_of_week' => $rule->day_of_week,
            'day_of_month' => $rule->day_of_month,
            'month_of_year' => $rule->month_of_year,
            'start_date' => $rule->start_date?->format('Y-m-d'),
            'end_date' => $rule->end_date?->format('Y-m-d'),
            'note' => $rule->note,
            'is_active' => (bool) $rule->is_active,
            'last_run_at' => $rule->last_run_at?->toIso8601String(),
            'schedule_label' => $this->service->formatScheduleLabel($rule),
            'current_cycle_key' => $cycleKey,
            'already_executed_this_cycle' => $executedThisCycle,
            'creator' => $rule->creator,
            'account' => $rule->account,
            'category' => $rule->category,
        ];
    }

    private function canModifyRule(RecurringRule $rule, Ledger $ledger): bool
    {
        $userId = auth()->id();

        return $rule->created_by === $userId
            || $ledger->owner_id === $userId
            || in_array($ledger->roleOf($userId), ['owner', 'admin'], true);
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

    private function fail(int $status, string $message)
    {
        return response()->json([
            'code' => $status,
            'message' => $message,
            'data' => null,
        ], $status);
    }
}
