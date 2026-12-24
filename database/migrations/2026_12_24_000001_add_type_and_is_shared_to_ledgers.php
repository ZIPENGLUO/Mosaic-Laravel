<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 为账本引入显式双字段模型（type + is_shared）及成员个人收支同步授权留痕：
 *   - ledgers.type: 'personal'（个人账本）| 'team'（团队账本）
 *   - ledgers.is_shared: 仅对团队账本生效，true 表示共享透明团队账本（经成员授权后自动汇总其个人账本收支），false 表示独立隔离团队/项目账本
 *   - ledger_members.sync_personal / sync_consented_at: 记录成员加入共享团队账本时的知情同意状态与时间戳
 */
return new class extends Migration
{
    public function up()
    {
        Schema::table('ledgers', function (Blueprint $table) {
            if (! Schema::hasColumn('ledgers', 'type')) {
                $table->string('type', 16)->default('personal')->after('owner_id');
            }
            if (! Schema::hasColumn('ledgers', 'is_shared')) {
                $table->boolean('is_shared')->default(false)->after('type');
            }
        });

        Schema::table('ledger_members', function (Blueprint $table) {
            if (! Schema::hasColumn('ledger_members', 'sync_personal')) {
                $table->boolean('sync_personal')->default(false)->after('role');
            }
            if (! Schema::hasColumn('ledger_members', 'sync_consented_at')) {
                $table->timestamp('sync_consented_at')->nullable()->after('sync_personal');
            }
        });

        // 历史数据智能回填：
        // 1) 成员数 > 1 的存量账本标记为 team
        $teamLedgerIds = DB::table('ledger_members')
            ->select('ledger_id')
            ->groupBy('ledger_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('ledger_id')
            ->all();

        if (! empty($teamLedgerIds)) {
            DB::table('ledgers')
                ->whereIn('id', $teamLedgerIds)
                ->update(['type' => 'team', 'is_shared' => false]);

            // 家庭类共享账本（名称含“家”）默认回填为共享透明团队账本，并补齐存量成员授权标记
            $familyLedgerIds = DB::table('ledgers')
                ->whereIn('id', $teamLedgerIds)
                ->where('name', 'like', '%家%')
                ->pluck('id')
                ->all();

            if (! empty($familyLedgerIds)) {
                DB::table('ledgers')
                    ->whereIn('id', $familyLedgerIds)
                    ->update(['is_shared' => true]);

                DB::table('ledger_members')
                    ->whereIn('ledger_id', $familyLedgerIds)
                    ->update([
                        'sync_personal' => true,
                        'sync_consented_at' => now(),
                    ]);
            }
        }
    }

    public function down()
    {
        Schema::table('ledger_members', function (Blueprint $table) {
            if (Schema::hasColumn('ledger_members', 'sync_consented_at')) {
                $table->dropColumn('sync_consented_at');
            }
            if (Schema::hasColumn('ledger_members', 'sync_personal')) {
                $table->dropColumn('sync_personal');
            }
        });

        Schema::table('ledgers', function (Blueprint $table) {
            if (Schema::hasColumn('ledgers', 'is_shared')) {
                $table->dropColumn('is_shared');
            }
            if (Schema::hasColumn('ledgers', 'type')) {
                $table->dropColumn('type');
            }
        });
    }
};
