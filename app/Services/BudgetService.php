<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\Ledger;
use App\Models\Notification;
use Carbon\Carbon;

class BudgetService
{
    /**
     * 汇总指定账本在某一月份的真实预算执行情况、分类占比与财务平和度。
     */
    public function summarizeMonth(Ledger $ledger, string $month): array
    {
        $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $end = $start->copy()->addMonth();

        $daysInMonth = $start->daysInMonth;
        $today = Carbon::today();
        if ($month === $today->format('Y-m')) {
            $daysRemaining = max(0, $daysInMonth - $today->day);
        } elseif ($start->isFuture()) {
            $daysRemaining = $daysInMonth;
        } else {
            $daysRemaining = 0;
        }

        $expenseBase = $ledger->effectiveTransactions()
            ->where('transactions.type', 'expense')
            ->where('transactions.occurred_at', '>=', $start)
            ->where('transactions.occurred_at', '<', $end);

        $totalSpent = round((float) (clone $expenseBase)->sum('transactions.amount'), 2);
        $totalIncome = round((float) $ledger->effectiveTransactions()
            ->where('transactions.type', 'income')
            ->where('transactions.occurred_at', '>=', $start)
            ->where('transactions.occurred_at', '<', $end)
            ->sum('transactions.amount'), 2);

        $spentByTopCategory = (clone $expenseBase)
            ->leftJoin('categories as c', 'c.id', '=', 'transactions.category_id')
            ->leftJoin('categories as p', 'p.id', '=', 'c.parent_id')
            ->selectRaw('COALESCE(p.id, c.id, 0) as top_id, SUM(transactions.amount) as total')
            ->groupByRaw('COALESCE(p.id, c.id, 0)')
            ->pluck('total', 'top_id');

        $budgets = Budget::query()
            ->where('ledger_id', $ledger->id)
            ->where('month', $month)
            ->with('category:id,name,type')
            ->orderByRaw('category_id IS NOT NULL')
            ->orderBy('id')
            ->get();

        $overall = null;
        $categoryItems = [];

        foreach ($budgets as $budget) {
            if ($budget->category_id === null) {
                $amount = round((float) $budget->amount, 2);
                $percent = $amount > 0 ? round(($totalSpent / $amount) * 100, 1) : 0.0;
                $overall = [
                    'id' => $budget->id,
                    'amount' => $amount,
                    'spent' => $totalSpent,
                    'remaining' => round($amount - $totalSpent, 2),
                    'percent' => $percent,
                    'alert_threshold' => (int) $budget->alert_threshold,
                    'status' => $this->resolveStatus($percent, (int) $budget->alert_threshold),
                ];
            } else {
                $catId = (int) $budget->category_id;
                $spent = round((float) ($spentByTopCategory[$catId] ?? 0.0), 2);
                $amount = round((float) $budget->amount, 2);
                $percent = $amount > 0 ? round(($spent / $amount) * 100, 1) : 0.0;
                $categoryItems[] = [
                    'id' => $budget->id,
                    'category_id' => $catId,
                    'name' => $budget->category?->name ?? '未知分类',
                    'amount' => $amount,
                    'spent' => $spent,
                    'remaining' => round($amount - $spent, 2),
                    'percent' => $percent,
                    'alert_threshold' => (int) $budget->alert_threshold,
                    'status' => $this->resolveStatus($percent, (int) $budget->alert_threshold),
                ];
            }
        }

        usort($categoryItems, static fn (array $a, array $b) => $b['percent'] <=> $a['percent']);

        $peaceScore = $this->computePeaceScore($overall, $categoryItems, $totalIncome, $totalSpent);
        $tip = $this->buildTip($overall, $categoryItems, $totalSpent);

        return [
            'month' => $month,
            'days_in_month' => $daysInMonth,
            'days_remaining' => $daysRemaining,
            'total_spent' => $totalSpent,
            'overall' => $overall,
            'categories' => $categoryItems,
            'peace_score' => $peaceScore,
            'tip' => $tip,
        ];
    }

    /**
     * 检查指定账本指定月份所有预算，达到警戒线或超支时为账本成员生成去重站内通知。
     */
    public function checkAndNotify(Ledger $ledger, string $month): int
    {
        $summary = $this->summarizeMonth($ledger, $month);
        $targets = [];

        if (is_array($summary['overall'])) {
            $targets[] = [
                'scope_key' => 'total',
                'scope_label' => '月度总预算',
                'item' => $summary['overall'],
            ];
        }

        foreach ($summary['categories'] as $cat) {
            $targets[] = [
                'scope_key' => 'cat:' . $cat['category_id'],
                'scope_label' => $cat['name'] . '预算',
                'item' => $cat,
            ];
        }

        if ($targets === []) {
            return 0;
        }

        $recipientIds = collect([$ledger->owner_id])
            ->merge($ledger->members()->pluck('user_id'))
            ->filter()
            ->map(static fn ($id) => (int) $id)
            ->unique()
            ->values();

        $created = 0;

        foreach ($targets as $target) {
            $item = $target['item'];
            $percent = (float) $item['percent'];
            $threshold = (int) $item['alert_threshold'];

            if ($percent >= 100.0) {
                $level = 'exceeded';
                $title = "「{$ledger->name}」{$month} {$target['scope_label']}已超支（{$percent}%，支出 ¥{$item['spent']} / 预算 ¥{$item['amount']}）";
            } elseif ($percent >= $threshold) {
                $level = 'warning';
                $title = "「{$ledger->name}」{$month} {$target['scope_label']}已达警戒线（{$percent}%，支出 ¥{$item['spent']} / 预算 ¥{$item['amount']}）";
            } else {
                continue;
            }

            $alertKey = "budget:{$ledger->id}:{$month}:{$target['scope_key']}:{$level}";

            foreach ($recipientIds as $uid) {
                $exists = Notification::query()
                    ->where('user_id', $uid)
                    ->where('type', 'budget_alert')
                    ->where('data->alert_key', $alertKey)
                    ->exists();

                if ($exists) {
                    continue;
                }

                Notification::create([
                    'user_id' => $uid,
                    'type' => 'budget_alert',
                    'invitation_id' => null,
                    'status' => 'pending',
                    'data' => [
                        'alert_key' => $alertKey,
                        'level' => $level,
                        'ledger_id' => $ledger->id,
                        'ledger_name' => $ledger->name,
                        'month' => $month,
                        'scope' => $target['scope_label'],
                        'spent' => $item['spent'],
                        'amount' => $item['amount'],
                        'percent' => $percent,
                        'title' => $title,
                    ],
                ]);
                $created++;
            }
        }

        return $created;
    }

    private function resolveStatus(float $percent, int $threshold): string
    {
        if ($percent >= 100.0) {
            return 'exceeded';
        }
        if ($percent >= $threshold) {
            return 'warning';
        }

        return 'safe';
    }

    private function computePeaceScore(?array $overall, array $categories, float $income, float $spent): array
    {
        if ($overall !== null) {
            $pct = (float) $overall['percent'];
            $status = $overall['status'];
        } elseif ($categories !== []) {
            $worst = $categories[0];
            $pct = (float) $worst['percent'];
            $status = $worst['status'];
        } else {
            return [
                'score' => null,
                'label' => '未设预算',
                'level' => 'unset',
            ];
        }

        if ($pct <= 100.0) {
            $score = (int) round(max(20, min(98, 100 - $pct * 0.45)));
        } else {
            $score = (int) round(max(10, 50 - min(40, ($pct - 100.0) * 0.8)));
        }

        if ($status === 'exceeded') {
            return ['score' => $score, 'label' => '已超预算', 'level' => 'danger'];
        }
        if ($status === 'warning') {
            return ['score' => $score, 'label' => '接近警戒', 'level' => 'warn'];
        }
        if ($pct <= 60.0) {
            return ['score' => $score, 'label' => '恬适充裕', 'level' => 'calm'];
        }

        return ['score' => $score, 'label' => '稳健可控', 'level' => 'steady'];
    }

    private function buildTip(?array $overall, array $categories, float $totalSpent): string
    {
        if ($overall === null && $categories === []) {
            return '暂未配置本月预算，点击右上角“配置预算”即可开启超支预警';
        }

        $exceeded = array_values(array_filter($categories, static fn ($c) => $c['status'] === 'exceeded'));
        if ($overall !== null && $overall['status'] === 'exceeded') {
            $over = number_format(abs($overall['remaining']), 2);

            return "提醒：本月总支出已超预算 ¥{$over}，建议暂缓非必要消费";
        }
        if ($exceeded !== []) {
            $first = $exceeded[0];

            return "提醒：「{$first['name']}」已达预算 {$first['percent']}%，超出限额";
        }

        $warning = array_values(array_filter($categories, static fn ($c) => $c['status'] === 'warning'));
        if ($overall !== null && $overall['status'] === 'warning') {
            return "提示：月度总预算已使用 {$overall['percent']}%，接近警戒线";
        }
        if ($warning !== []) {
            $first = $warning[0];

            return "提示：「{$first['name']}」支出达预算 {$first['percent']}%，其余各项均在安全区";
        }

        return $totalSpent > 0
            ? '当前预算执行良好，各项支出均处于稳健安全区间'
            : '本月暂未产生支出，预算额度充足';
    }
}
