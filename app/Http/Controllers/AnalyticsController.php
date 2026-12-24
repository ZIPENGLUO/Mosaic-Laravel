<?php

namespace App\Http\Controllers;

use App\Models\Ledger;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * 统计分析聚合接口：按月度/季度/年度与成员维度汇总 KPI、收支走势、分类构成与成员支出分工。
 */
class AnalyticsController extends Controller
{
    private const ROLE_LABELS = [
        'owner' => '账本所有者',
        'admin' => '管理员',
        'member' => '成员',
    ];

    public function show(Request $request, $id)
    {
        $ledger = Ledger::findOrFail($id);
        abort_unless($ledger->owner_id === auth()->id() || $ledger->hasMember(auth()->id()), 403, '无权访问该账本');

        $data = $request->validate([
            'dimension' => 'sometimes|in:month,quarter,year',
            'year' => 'sometimes|integer|min:2000|max:2100',
            'member_id' => 'sometimes|nullable|integer',
        ]);

        $dimension = $data['dimension'] ?? 'month';
        $memberId = isset($data['member_id']) ? (int) $data['member_id'] : null;
        $currentYear = Carbon::now()->year;

        $txYears = $ledger->effectiveTransactions()
            ->selectRaw('YEAR(occurred_at) as yr')
            ->groupByRaw('YEAR(occurred_at)')
            ->orderByDesc('yr')
            ->pluck('yr')
            ->map(fn ($y) => (int) $y)
            ->all();

        $latestTxYear = $txYears[0] ?? $currentYear;
        $year = isset($data['year']) ? (int) $data['year'] : $latestTxYear;

        $availableYears = collect($txYears)
            ->push($currentYear)
            ->push($year)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        if ($dimension === 'year') {
            $endYear = max($currentYear, $latestTxYear, $year);
            $earliestTxYear = ! empty($txYears) ? min($txYears) : ($endYear - 2);
            $startYear = max($endYear - 5, min($endYear - 2, $earliestTxYear));
            $start = Carbon::create($startYear, 1, 1, 0, 0, 0);
            $end = Carbon::create($endYear, 12, 31, 23, 59, 59);
            $dateRangeLabel = "{$startYear}年 - {$endYear}年";
        } else {
            $startYear = $year;
            $endYear = $year;
            $start = Carbon::create($year, 1, 1, 0, 0, 0);
            $end = Carbon::create($year, 12, 31, 23, 59, 59);
            $dateRangeLabel = $dimension === 'quarter' ? "{$year}年 Q1 - Q4" : "{$year}年 1月 - 12月";
        }

        $filteredQuery = $ledger->effectiveTransactions()->whereBetween('occurred_at', [$start, $end]);
        if ($memberId) {
            $filteredQuery->where('created_by', $memberId);
        }

        $totalIncome = round((float) (clone $filteredQuery)->where('type', 'income')->sum('amount'), 2);
        $totalExpense = round((float) (clone $filteredQuery)->where('type', 'expense')->sum('amount'), 2);
        $transactionCount = (clone $filteredQuery)->count();

        $activeMonths = (int) (clone $filteredQuery)
            ->selectRaw('COUNT(DISTINCT DATE_FORMAT(occurred_at, "%Y-%m")) as cnt')
            ->value('cnt');
        if ($totalExpense > 0 && $activeMonths < 1) {
            $activeMonths = 1;
        }

        $trend = $this->buildTrend($filteredQuery, $dimension, $year, $startYear, $endYear, $currentYear);
        $categories = $this->buildCategoryBreakdown($filteredQuery, $totalExpense);

        $kpi = [
            'total_income' => $totalIncome,
            'total_expense' => $totalExpense,
            'net_savings' => round($totalIncome - $totalExpense, 2),
            'transaction_count' => $transactionCount,
            'active_months' => $activeMonths,
            'avg_monthly_expense' => $totalExpense > 0 ? round($totalExpense / max(1, $activeMonths), 2) : 0.0,
            'savings_rate' => $totalIncome > 0 ? round((($totalIncome - $totalExpense) / $totalIncome) * 100, 1) : null,
            'top_category' => $categories[0] ?? null,
        ];

        $memberDivision = $this->buildMemberDivision($ledger, $start, $end);

        return response()->json([
            'code' => 200,
            'message' => 'success',
            'data' => [
                'dimension' => $dimension,
                'year' => $year,
                'available_years' => $availableYears,
                'date_range_label' => $dateRangeLabel,
                'kpi' => $kpi,
                'trend' => $trend,
                'categories' => $categories,
                'member_division' => $memberDivision,
            ],
        ]);
    }

    private function buildTrend($filteredQuery, string $dimension, int $year, int $startYear, int $endYear, int $currentYear): array
    {
        $labels = [];
        $incomes = [];
        $expenses = [];

        if ($dimension === 'month') {
            $rows = (clone $filteredQuery)
                ->selectRaw('MONTH(occurred_at) as bucket, type, SUM(amount) as total')
                ->groupByRaw('MONTH(occurred_at), type')
                ->get();
            $map = [];
            foreach ($rows as $row) {
                $map[(int) $row->bucket][$row->type] = (float) $row->total;
            }
            for ($m = 1; $m <= 12; $m++) {
                $labels[] = "{$m}月";
                $incomes[] = round($map[$m]['income'] ?? 0.0, 2);
                $expenses[] = round($map[$m]['expense'] ?? 0.0, 2);
            }
        } elseif ($dimension === 'quarter') {
            $rows = (clone $filteredQuery)
                ->selectRaw('QUARTER(occurred_at) as bucket, type, SUM(amount) as total')
                ->groupByRaw('QUARTER(occurred_at), type')
                ->get();
            $map = [];
            foreach ($rows as $row) {
                $map[(int) $row->bucket][$row->type] = (float) $row->total;
            }
            for ($q = 1; $q <= 4; $q++) {
                $labels[] = "{$year} Q{$q}";
                $incomes[] = round($map[$q]['income'] ?? 0.0, 2);
                $expenses[] = round($map[$q]['expense'] ?? 0.0, 2);
            }
        } else {
            $rows = (clone $filteredQuery)
                ->selectRaw('YEAR(occurred_at) as bucket, type, SUM(amount) as total')
                ->groupByRaw('YEAR(occurred_at), type')
                ->get();
            $map = [];
            foreach ($rows as $row) {
                $map[(int) $row->bucket][$row->type] = (float) $row->total;
            }
            for ($y = $startYear; $y <= $endYear; $y++) {
                $labels[] = "{$y}年度";
                $incomes[] = round($map[$y]['income'] ?? 0.0, 2);
                $expenses[] = round($map[$y]['expense'] ?? 0.0, 2);
            }
        }

        $net = [];
        $highlightIndex = null;
        foreach ($incomes as $i => $inc) {
            $exp = $expenses[$i];
            $net[] = round($inc - $exp, 2);
            if ($inc > 0 || $exp > 0) {
                $highlightIndex = $i;
            }
        }

        if ($highlightIndex === null) {
            $highlightIndex = ($dimension === 'month' && $year === $currentYear)
                ? (Carbon::now()->month - 1)
                : 0;
        }

        return [
            'labels' => $labels,
            'incomes' => $incomes,
            'expenses' => $expenses,
            'net' => $net,
            'highlight_index' => $highlightIndex,
        ];
    }

    private function buildCategoryBreakdown($filteredQuery, float $totalExpense): array
    {
        return (clone $filteredQuery)
            ->where('transactions.type', 'expense')
            ->leftJoin('categories as c', 'c.id', '=', 'transactions.category_id')
            ->leftJoin('categories as p', 'p.id', '=', 'c.parent_id')
            ->selectRaw("COALESCE(p.id, c.id, 0) as category_key, COALESCE(p.name, c.name, '未分类') as name, SUM(transactions.amount) as total")
            ->groupByRaw("COALESCE(p.id, c.id, 0), COALESCE(p.name, c.name, '未分类')")
            ->orderByDesc('total')
            ->get()
            ->map(static function ($row) use ($totalExpense): array {
                $amount = round((float) $row->total, 2);

                return [
                    'name' => $row->name,
                    'amount' => $amount,
                    'percent' => $totalExpense > 0 ? round(($amount / $totalExpense) * 100, 1) : 0.0,
                ];
            })
            ->values()
            ->all();
    }

    private function buildMemberDivision(Ledger $ledger, Carbon $start, Carbon $end): array
    {
        $members = $ledger->members()->with('user:id,name,avatar')->get();
        if ($members->isEmpty()) {
            $ledger->loadMissing('owner:id,name,avatar');
            $membersList = $ledger->owner ? [[
                'user_id' => $ledger->owner->id,
                'name' => $ledger->owner->name,
                'avatar' => $ledger->owner->avatar ?: '/avatars/user-lin.png',
                'role' => 'owner',
            ]] : [];
        } else {
            $membersList = $members->map(static fn ($m): array => [
                'user_id' => $m->user_id,
                'name' => $m->user?->name ?? "用户{$m->user_id}",
                'avatar' => $m->user?->avatar ?: '/avatars/user-lin.png',
                'role' => $m->role,
            ])->all();
        }

        $memberTotals = $ledger->effectiveTransactions()
            ->whereBetween('occurred_at', [$start, $end])
            ->where('type', 'expense')
            ->selectRaw('created_by, SUM(amount) as total, COUNT(*) as cnt')
            ->groupBy('created_by')
            ->get()
            ->keyBy('created_by');

        $memberCategoryRows = $ledger->effectiveTransactions()
            ->whereBetween('occurred_at', [$start, $end])
            ->where('transactions.type', 'expense')
            ->leftJoin('categories as c', 'c.id', '=', 'transactions.category_id')
            ->leftJoin('categories as p', 'p.id', '=', 'c.parent_id')
            ->selectRaw("transactions.created_by, COALESCE(p.name, c.name, '未分类') as cat_name, SUM(transactions.amount) as total")
            ->groupByRaw("transactions.created_by, COALESCE(p.id, c.id, 0), COALESCE(p.name, c.name, '未分类')")
            ->orderByDesc('total')
            ->get()
            ->groupBy('created_by');

        $grandExpense = (float) $memberTotals->sum('total');

        return collect($membersList)->map(static function ($member) use ($memberTotals, $memberCategoryRows, $grandExpense): array {
            $uid = $member['user_id'];
            $stat = $memberTotals->get($uid);
            $amount = round((float) ($stat->total ?? 0), 2);
            $count = (int) ($stat->cnt ?? 0);

            $topCategories = ($memberCategoryRows->get($uid) ?? collect())
                ->take(3)
                ->map(static function ($row) use ($amount): array {
                    $catAmount = round((float) $row->total, 2);

                    return [
                        'label' => $row->cat_name,
                        'amount' => $catAmount,
                        'percent' => $amount > 0 ? round(($catAmount / $amount) * 100, 1) : 0.0,
                    ];
                })
                ->values()
                ->all();

            return [
                'id' => $uid,
                'name' => $member['name'],
                'role' => self::ROLE_LABELS[$member['role']] ?? $member['role'],
                'avatar' => $member['avatar'],
                'amount' => $amount,
                'percent' => $grandExpense > 0 ? round(($amount / $grandExpense) * 100, 1) : 0.0,
                'count' => $count,
                'top_categories' => $topCategories,
            ];
        })->sortByDesc('amount')->values()->all();
    }
}
