<?php

namespace App\Services;

use App\Models\RecurringRule;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class RecurringTransactionService
{
    private const WEEKDAYS = [
        1 => '周一',
        2 => '周二',
        3 => '周三',
        4 => '周四',
        5 => '周五',
        6 => '周六',
        7 => '周日',
    ];

    /**
     * 判断指定规则在某一天是否到达执行日；若是则返回周期键与入账时间，否则返回 null。
     *
     * @return array{cycle_key: string, occurred_at: Carbon}|null
     */
    public function computeCycleForDate(RecurringRule $rule, Carbon $date): ?array
    {
        if (! $rule->is_active) {
            return null;
        }

        $target = $date->copy()->startOfDay();
        $start = Carbon::parse($rule->start_date)->startOfDay();
        if ($target->lt($start)) {
            return null;
        }
        if ($rule->end_date !== null) {
            $end = Carbon::parse($rule->end_date)->startOfDay();
            if ($target->gt($end)) {
                return null;
            }
        }

        $due = false;
        switch ($rule->frequency) {
            case 'daily':
                $due = true;
                break;
            case 'weekly':
                $dow = max(1, min(7, (int) ($rule->day_of_week ?: $start->dayOfWeekIso)));
                $due = $target->dayOfWeekIso === $dow;
                break;
            case 'monthly':
                $dom = max(1, min(31, (int) ($rule->day_of_month ?: $start->day)));
                $effectiveDom = min($dom, $target->daysInMonth);
                $due = $target->day === $effectiveDom;
                break;
            case 'yearly':
                $moy = max(1, min(12, (int) ($rule->month_of_year ?: $start->month)));
                $dom = max(1, min(31, (int) ($rule->day_of_month ?: $start->day)));
                $daysInTargetMonth = Carbon::create($target->year, $moy, 1)->daysInMonth;
                $effectiveDom = min($dom, $daysInTargetMonth);
                $due = $target->month === $moy && $target->day === $effectiveDom;
                break;
        }

        if (! $due) {
            return null;
        }

        return [
            'cycle_key' => $this->computeCurrentCycleKey($rule, $target),
            'occurred_at' => $target->copy()->setTime(9, 0, 0),
        ];
    }

    public function computeCurrentCycleKey(RecurringRule $rule, ?Carbon $date = null): string
    {
        $d = ($date ? $date->copy() : Carbon::today());

        return match ($rule->frequency) {
            'daily' => $d->format('Y-m-d'),
            'weekly' => $d->format('o-\WW'),
            'monthly' => $d->format('Y-m'),
            'yearly' => $d->format('Y'),
            default => $d->format('Y-m-d'),
        };
    }

    public function formatScheduleLabel(RecurringRule $rule): string
    {
        return match ($rule->frequency) {
            'daily' => '每日自动执行',
            'weekly' => '每' . (self::WEEKDAYS[$rule->day_of_week ?: 1] ?? '周一') . '执行',
            'monthly' => '每月 ' . ($rule->day_of_month ?: 1) . ' 日执行',
            'yearly' => '每年 ' . ($rule->month_of_year ?: 1) . ' 月 ' . ($rule->day_of_month ?: 1) . ' 日执行',
            default => $rule->frequency,
        };
    }

    /**
     * 按规则与周期键幂等生成一条 source='recurring' 流水（含软删除检查与数据库唯一索引兜底）。
     *
     * @return array{status: string, cycle_key: string, transaction: ?Transaction, reason?: string}
     */
    public function executeRule(RecurringRule $rule, string $cycleKey, Carbon $occurredAt): array
    {
        if (! $rule->account_id || ! $rule->category_id) {
            return [
                'status' => 'skipped',
                'cycle_key' => $cycleKey,
                'transaction' => null,
                'reason' => '规则关联账户或分类已被删除，无法生成流水',
            ];
        }

        // 已生成（哪怕被用户软删除）都不再为同一周期重复补记
        $exists = Transaction::withTrashed()
            ->where('recurring_rule_id', $rule->id)
            ->where('recurring_cycle_key', $cycleKey)
            ->exists();

        if ($exists) {
            return [
                'status' => 'duplicate',
                'cycle_key' => $cycleKey,
                'transaction' => null,
            ];
        }

        try {
            $tx = DB::transaction(function () use ($rule, $cycleKey, $occurredAt) {
                $tx = Transaction::create([
                    'ledger_id' => $rule->ledger_id,
                    'account_id' => $rule->account_id,
                    'category_id' => $rule->category_id,
                    'created_by' => $rule->created_by,
                    'type' => $rule->type,
                    'amount' => round((float) $rule->amount, 2),
                    'occurred_at' => $occurredAt->format('Y-m-d H:i:s'),
                    'merchant' => $rule->title,
                    'note' => trim((string) ($rule->note ?? '')) !== ''
                        ? $rule->note
                        : ("[周期自动入账] " . $rule->title),
                    'source' => 'recurring',
                    'recurring_rule_id' => $rule->id,
                    'recurring_cycle_key' => $cycleKey,
                ]);

                $rule->forceFill(['last_run_at' => Carbon::now()])->save();

                return $tx;
            });
        } catch (QueryException $e) {
            // 并发条件下捕获 MySQL 23000 唯一索引冲突 (uniq_transactions_recurring_rule_cycle)
            if ((string) $e->getCode() === '23000') {
                return [
                    'status' => 'duplicate',
                    'cycle_key' => $cycleKey,
                    'transaction' => null,
                ];
            }
            throw $e;
        }

        if ($tx->type === 'expense') {
            try {
                $rule->loadMissing('ledger');
                if ($rule->ledger) {
                    app(BudgetService::class)->checkAndNotify($rule->ledger, $occurredAt->format('Y-m'));
                }
            } catch (Throwable $e) {
                Log::warning('Budget check failed after recurring tx', [
                    'rule_id' => $rule->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        ActivityLogService::record(
            $rule->ledger_id,
            'recurring.execute',
            sprintf('周期规则「%s」自动生成流水 ¥%s（周期 %s）', $rule->title, number_format((float) $tx->amount, 2, '.', ''), $cycleKey),
            'transaction',
            $tx->id,
            ['rule_id' => $rule->id, 'cycle_key' => $cycleKey],
            $rule->created_by
        );

        return [
            'status' => 'created',
            'cycle_key' => $cycleKey,
            'transaction' => $tx,
        ];
    }

    /**
     * 批量扫描并执行指定日期到期的启用规则。
     *
     * @return array{date: string, checked: int, created: int, duplicates: int, skipped: int}
     */
    public function runDueRules(?Carbon $forDate = null, ?int $ledgerId = null): array
    {
        $targetDate = ($forDate ? $forDate->copy() : Carbon::today());
        $query = RecurringRule::query()->where('is_active', true)->with('ledger');
        if ($ledgerId !== null) {
            $query->where('ledger_id', $ledgerId);
        }

        $checked = 0;
        $created = 0;
        $duplicates = 0;
        $skipped = 0;

        foreach ($query->orderBy('id')->get() as $rule) {
            $checked++;
            $due = $this->computeCycleForDate($rule, $targetDate);
            if ($due === null) {
                continue;
            }
            $res = $this->executeRule($rule, $due['cycle_key'], $due['occurred_at']);
            if ($res['status'] === 'created') {
                $created++;
            } elseif ($res['status'] === 'duplicate') {
                $duplicates++;
            } else {
                $skipped++;
            }
        }

        return [
            'date' => $targetDate->toDateString(),
            'checked' => $checked,
            'created' => $created,
            'duplicates' => $duplicates,
            'skipped' => $skipped,
        ];
    }
}
