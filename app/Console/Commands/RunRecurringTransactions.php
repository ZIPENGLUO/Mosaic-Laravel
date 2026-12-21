<?php

namespace App\Console\Commands;

use App\Services\RecurringTransactionService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class RunRecurringTransactions extends Command
{
    protected $signature = 'recurring:run {--date= : 指定执行日期 YYYY-MM-DD，默认当天} {--ledger= : 仅执行指定账本 ID}';

    protected $description = '扫描并执行到期的周期性收支规则（按规则编号与执行周期幂等防重）';

    public function handle(RecurringTransactionService $service): int
    {
        $dateOpt = $this->option('date');
        $ledgerOpt = $this->option('ledger');

        $forDate = $dateOpt ? Carbon::parse($dateOpt) : Carbon::today();
        $ledgerId = $ledgerOpt !== null && $ledgerOpt !== '' ? (int) $ledgerOpt : null;

        $stats = $service->runDueRules($forDate, $ledgerId);

        $this->info(sprintf(
            '[%s] checked=%d created=%d duplicates=%d skipped=%d',
            $stats['date'],
            $stats['checked'],
            $stats['created'],
            $stats['duplicates'],
            $stats['skipped']
        ));

        return self::SUCCESS;
    }
}
