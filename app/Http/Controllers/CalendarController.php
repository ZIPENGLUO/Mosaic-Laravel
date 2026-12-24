<?php

namespace App\Http\Controllers;

use App\Models\Ledger;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * 财务日历聚合接口：按月返回每日收支汇总与流水明细。
 */
class CalendarController extends Controller
{
    public function show(Request $request, $id)
    {
        $ledger = Ledger::findOrFail($id);
        abort_unless($ledger->owner_id === auth()->id() || $ledger->hasMember(auth()->id()), 403, '无权访问该账本');

        $data = $request->validate([
            'month' => ['sometimes', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ]);

        $month = $data['month'] ?? Carbon::now()->format('Y-m');
        $start = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfDay();
        $end = $start->copy()->endOfMonth();

        $records = $ledger->effectiveTransactions()
            ->whereBetween('occurred_at', [$start, $end])
            ->with([
                'account:id,name,type',
                'category:id,name,parent_id,type,icon',
                'category.parent:id,name',
                'creator:id,name,avatar',
            ])
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->get();

        $income = 0.0;
        $expense = 0.0;
        $days = [];
        $transactions = [];

        foreach ($records as $tx) {
            $amount = (float) $tx->amount;
            $dateStr = $tx->occurred_at->format('Y-m-d');

            if (! isset($days[$dateStr])) {
                $days[$dateStr] = ['income' => 0.0, 'expense' => 0.0, 'net' => 0.0, 'count' => 0, 'event_count' => 0];
            }

            if ($tx->type === 'income') {
                $income += $amount;
                $days[$dateStr]['income'] = round($days[$dateStr]['income'] + $amount, 2);
            } else {
                $expense += $amount;
                $days[$dateStr]['expense'] = round($days[$dateStr]['expense'] + $amount, 2);
            }
            $days[$dateStr]['net'] = round($days[$dateStr]['income'] - $days[$dateStr]['expense'], 2);
            $days[$dateStr]['count']++;

            $transactions[] = [
                'id' => $tx->id,
                'type' => $tx->type,
                'amount' => $amount,
                'occurred_at' => $tx->occurred_at->format('Y-m-d H:i:s'),
                'date' => $dateStr,
                'time' => $tx->occurred_at->format('H:i'),
                'merchant' => $tx->merchant,
                'note' => $tx->note,
                'source' => $tx->source,
                'account_id' => $tx->account_id,
                'category_id' => $tx->category_id,
                'account' => $tx->account ? [
                    'id' => $tx->account->id,
                    'name' => $tx->account->name,
                    'type' => $tx->account->type,
                ] : null,
                'category' => $tx->category ? [
                    'id' => $tx->category->id,
                    'name' => $tx->category->name,
                    'parent_id' => $tx->category->parent_id,
                    'parent_name' => $tx->category->parent?->name,
                    'type' => $tx->category->type,
                    'icon' => $tx->category->icon,
                ] : null,
                'creator' => $tx->creator ? [
                    'id' => $tx->creator->id,
                    'name' => $tx->creator->name,
                    'avatar' => $tx->creator->avatar,
                ] : null,
            ];
        }

        $eventRecords = $ledger->calendarEvents()
            ->whereBetween('event_date', [$start->toDateString(), $end->toDateString()])
            ->with('creator:id,name,avatar')
            ->orderBy('event_date')
            ->orderByRaw('event_time IS NULL, event_time ASC')
            ->orderBy('id')
            ->get();

        $events = [];
        foreach ($eventRecords as $ev) {
            $dateStr = $ev->event_date->format('Y-m-d');
            if (! isset($days[$dateStr])) {
                $days[$dateStr] = ['income' => 0.0, 'expense' => 0.0, 'net' => 0.0, 'count' => 0, 'event_count' => 0];
            }
            $days[$dateStr]['event_count']++;

            $events[] = [
                'id' => $ev->id,
                'ledger_id' => $ev->ledger_id,
                'created_by' => $ev->created_by,
                'title' => $ev->title,
                'event_date' => $dateStr,
                'event_time' => $ev->event_time,
                'amount_hint' => $ev->amount_hint !== null ? (float) $ev->amount_hint : null,
                'status' => $ev->status,
                'note' => $ev->note,
                'creator' => $ev->creator ? [
                    'id' => $ev->creator->id,
                    'name' => $ev->creator->name,
                    'avatar' => $ev->creator->avatar,
                ] : null,
            ];
        }

        $availableMonths = $ledger->effectiveTransactions()
            ->selectRaw("DATE_FORMAT(occurred_at, '%Y-%m') as ym")
            ->groupByRaw("DATE_FORMAT(occurred_at, '%Y-%m')")
            ->orderByDesc('ym')
            ->limit(24)
            ->pluck('ym')
            ->values();

        return response()->json([
            'code' => 200,
            'message' => 'success',
            'data' => [
                'month' => $month,
                'currency' => $ledger->currency,
                'summary' => [
                    'income' => round($income, 2),
                    'expense' => round($expense, 2),
                    'net' => round($income - $expense, 2),
                    'count' => count($transactions),
                    'event_count' => count($events),
                ],
                'days' => empty($days) ? (object) [] : $days,
                'transactions' => $transactions,
                'events' => $events,
                'available_months' => $availableMonths,
            ],
        ]);
    }
}
