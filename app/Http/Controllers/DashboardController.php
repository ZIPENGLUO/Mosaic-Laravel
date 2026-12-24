<?php
namespace App\Http\Controllers;

use App\Models\Ledger;
use App\Services\BudgetService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function show(Request $request, $id)
    {
        $ledger = Ledger::findOrFail($id);
        abort_unless($ledger->owner_id === auth()->id() || $ledger->hasMember(auth()->id()), 403, '无权访问该账本');
        $data = $request->validate(['days' => 'sometimes|integer|in:7,14,30']);
        $days = (int) ($data['days'] ?? 30);
        $today = Carbon::today();
        $end = $today->copy()->addDay();
        $requestedStart = $today->copy()->subDays($days - 1);
        $rows = $ledger->effectiveTransactions()->where('occurred_at', '>=', $requestedStart)->where('occurred_at', '<', $end)
            ->selectRaw('DATE(occurred_at) as day, type, SUM(amount) as total')->groupByRaw('DATE(occurred_at), type')->get();
        $totals = [];
        foreach ($rows as $row) { $totals[$row->day][$row->type] = (float) $row->total; }

        $trend = [];
        $trendMeta = [
            'mode' => 'window',
            'requested_days' => $days,
            'actual_days' => 0,
            'start_date' => null,
            'end_date' => null,
        ];

        if (! empty($totals)) {
            $activeDays = array_keys($totals);
            sort($activeDays);
            $firstActiveDay = Carbon::parse($activeDays[0])->startOfDay();
            if ($firstActiveDay->gt($requestedStart)) {
                $effectiveStart = $firstActiveDay;
                $trendMeta['mode'] = 'from_first_day';
            } else {
                $effectiveStart = $requestedStart;
                $trendMeta['mode'] = 'window';
            }
            for ($date = $effectiveStart->copy(); $date->lt($end); $date->addDay()) {
                $key = $date->toDateString();
                $trend[] = ['date' => $key, 'income' => $totals[$key]['income'] ?? 0, 'expense' => $totals[$key]['expense'] ?? 0];
            }
        } else {
            $latestTxAt = $ledger->effectiveTransactions()->where('occurred_at', '<', $end)->max('occurred_at');
            if ($latestTxAt) {
                $anchorEnd = Carbon::parse($latestTxAt)->startOfDay()->addDay();
                $anchorStart = $anchorEnd->copy()->subDays($days);
                $histRows = $ledger->effectiveTransactions()->where('occurred_at', '>=', $anchorStart)->where('occurred_at', '<', $anchorEnd)
                    ->selectRaw('DATE(occurred_at) as day, type, SUM(amount) as total')->groupByRaw('DATE(occurred_at), type')->get();
                $histTotals = [];
                foreach ($histRows as $row) { $histTotals[$row->day][$row->type] = (float) $row->total; }
                if (! empty($histTotals)) {
                    $histDays = array_keys($histTotals);
                    sort($histDays);
                    $effectiveStart = Carbon::parse($histDays[0])->startOfDay();
                    $trendMeta['mode'] = 'historical_fallback';
                    for ($date = $effectiveStart->copy(); $date->lt($anchorEnd); $date->addDay()) {
                        $key = $date->toDateString();
                        $trend[] = ['date' => $key, 'income' => $histTotals[$key]['income'] ?? 0, 'expense' => $histTotals[$key]['expense'] ?? 0];
                    }
                } else {
                    $trendMeta['mode'] = 'empty';
                }
            } else {
                $trendMeta['mode'] = 'empty';
            }
        }

        $trendMeta['actual_days'] = count($trend);
        if (! empty($trend)) {
            $trendMeta['start_date'] = $trend[0]['date'];
            $trendMeta['end_date'] = $trend[count($trend) - 1]['date'];
        }
        $month = $ledger->effectiveTransactions()->where('occurred_at', '>=', $today->copy()->startOfMonth())->where('occurred_at', '<', $end);
        $income = (float) (clone $month)->where('type', 'income')->sum('amount');
        $expense = (float) (clone $month)->where('type', 'expense')->sum('amount');
        $categories = (clone $month)->where('transactions.type', 'expense')
            ->leftJoin('categories as c', 'c.id', '=', 'transactions.category_id')
            ->leftJoin('categories as p', 'p.id', '=', 'c.parent_id')
            ->selectRaw("COALESCE(p.id, c.id, 0) as category_key, COALESCE(p.name, c.name, '未分类') as name, SUM(transactions.amount) as total")
            ->groupByRaw("COALESCE(p.id, c.id, 0), COALESCE(p.name, c.name, '未分类')")
            ->orderByDesc('total')->get()->map(fn ($c) => ['name' => $c->name, 'value' => (float) $c->total]);
        $recent = $ledger->effectiveTransactions()->where('occurred_at', '<', $end)->with('creator:id,name')->orderByDesc('occurred_at')->orderByDesc('id')->limit(6)->get();
        $todayQuery = $ledger->effectiveTransactions()->where('occurred_at', '>=', $today)->where('occurred_at', '<', $end);
        $todaySummary = [
            'count' => (clone $todayQuery)->count(),
            'expense' => (float) (clone $todayQuery)->where('type', 'expense')->sum('amount'),
            'income' => (float) (clone $todayQuery)->where('type', 'income')->sum('amount'),
        ];
        $budget = app(BudgetService::class)->summarizeMonth($ledger, $today->format('Y-m'));

        return response()->json(['code' => 200, 'message' => 'success', 'data' => [
            'currency' => $ledger->currency, 'summary' => ['income' => $income, 'expense' => $expense, 'net' => round($income - $expense, 2)],
            'today' => $todaySummary,
            'trend' => $trend, 'trend_meta' => $trendMeta, 'categories' => $categories, 'recent' => $recent,
            'budget' => $budget,
        ]]);
    }
}
