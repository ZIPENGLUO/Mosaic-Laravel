<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Category;
use App\Models\Ledger;
use App\Models\LedgerMember;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AggregationApiTest extends TestCase
{
    use DatabaseTransactions;

    public function test_dashboard_calendar_and_analytics_endpoints_return_accurate_aggregated_data(): void
    {
        $owner = User::create([
            'name' => '测试主理人',
            'email' => 'agg_owner_'.uniqid().'@mosaic.test',
            'password' => Hash::make('password'),
            'avatar' => '/avatars/user-lin.png',
        ]);
        $member = User::create([
            'name' => '测试成员',
            'email' => 'agg_member_'.uniqid().'@mosaic.test',
            'password' => Hash::make('password'),
            'avatar' => '/avatars/member-chen.png',
        ]);
        $outsider = User::create([
            'name' => '局外人',
            'email' => 'agg_outsider_'.uniqid().'@mosaic.test',
            'password' => Hash::make('password'),
        ]);

        $ledger = Ledger::create([
            'name' => '测试聚合账本',
            'currency' => 'CNY',
            'owner_id' => $owner->id,
        ]);
        $ledger->members()->create(['user_id' => $owner->id, 'role' => 'owner']);
        $ledger->members()->create(['user_id' => $member->id, 'role' => 'member']);

        $ownerAcc = Account::create(['user_id' => $owner->id, 'name' => '微信', 'type' => 'wechat', 'opening_balance' => 0]);
        $memberAcc = Account::create(['user_id' => $member->id, 'name' => '支付宝', 'type' => 'alipay', 'opening_balance' => 0]);

        $expenseCat = Category::where('type', 'expense')->whereNotNull('parent_id')->with('parent')->firstOrFail();
        $incomeCat = Category::where('type', 'income')->whereNotNull('parent_id')->with('parent')->firstOrFail();

        $todayStr = Carbon::today()->toDateString();
        $thisMonth = Carbon::today()->format('Y-m');
        $year = Carbon::today()->year;

        // 今日支出 120（owner）+ 今日收入 1000（owner）
        Transaction::create([
            'ledger_id' => $ledger->id,
            'account_id' => $ownerAcc->id,
            'category_id' => $expenseCat->id,
            'created_by' => $owner->id,
            'type' => 'expense',
            'amount' => 120.00,
            'occurred_at' => "{$todayStr} 10:00:00",
            'merchant' => '测试咖啡',
            'source' => 'manual',
        ]);
        Transaction::create([
            'ledger_id' => $ledger->id,
            'account_id' => $ownerAcc->id,
            'category_id' => $incomeCat->id,
            'created_by' => $owner->id,
            'type' => 'income',
            'amount' => 1000.00,
            'occurred_at' => "{$todayStr} 11:00:00",
            'merchant' => '测试奖金',
            'source' => 'manual',
        ]);
        // member 支出 80
        Transaction::create([
            'ledger_id' => $ledger->id,
            'account_id' => $memberAcc->id,
            'category_id' => $expenseCat->id,
            'created_by' => $member->id,
            'type' => 'expense',
            'amount' => 80.00,
            'occurred_at' => "{$todayStr} 12:00:00",
            'merchant' => '成员买菜',
            'source' => 'manual',
        ]);
        // 已软删除的流水（必须排除）
        $deletedTx = Transaction::create([
            'ledger_id' => $ledger->id,
            'account_id' => $ownerAcc->id,
            'category_id' => $expenseCat->id,
            'created_by' => $owner->id,
            'type' => 'expense',
            'amount' => 999.00,
            'occurred_at' => "{$todayStr} 13:00:00",
            'merchant' => '已删除项',
            'source' => 'manual',
        ]);
        $deletedTx->delete();

        $ownerToken = auth('api')->login($owner);
        $outsiderToken = auth('api')->login($outsider);

        // 1. 非成员 403 拦截
        $this->withToken($outsiderToken)->getJson("/api/ledgers/{$ledger->id}/calendar?month={$thisMonth}")->assertStatus(403);
        $this->withToken($outsiderToken)->getJson("/api/ledgers/{$ledger->id}/analytics")->assertStatus(403);

        // 2. Dashboard today 字段
        $dashRes = $this->withToken($ownerToken)->getJson("/api/ledgers/{$ledger->id}/dashboard?days=7");
        $dashRes->assertStatus(200)
            ->assertJsonPath('data.today.count', 3)
            ->assertJsonPath('data.today.expense', 200)
            ->assertJsonPath('data.today.income', 1000);

        // 3. Calendar 接口
        $calRes = $this->withToken($ownerToken)->getJson("/api/ledgers/{$ledger->id}/calendar?month={$thisMonth}");
        $calRes->assertStatus(200)
            ->assertJsonPath('data.month', $thisMonth)
            ->assertJsonPath('data.summary.income', 1000)
            ->assertJsonPath('data.summary.expense', 200)
            ->assertJsonPath('data.summary.net', 800)
            ->assertJsonPath('data.summary.count', 3)
            ->assertJsonPath("data.days.{$todayStr}.expense", 200)
            ->assertJsonPath("data.days.{$todayStr}.income", 1000)
            ->assertJsonCount(3, 'data.transactions');

        // 4. Analytics month / quarter / year + member_id 筛选
        $anaMonth = $this->withToken($ownerToken)->getJson("/api/ledgers/{$ledger->id}/analytics?dimension=month&year={$year}");
        $anaMonth->assertStatus(200)
            ->assertJsonPath('data.kpi.total_income', 1000)
            ->assertJsonPath('data.kpi.total_expense', 200)
            ->assertJsonPath('data.kpi.net_savings', 800)
            ->assertJsonPath('data.kpi.savings_rate', 80)
            ->assertJsonCount(12, 'data.trend.labels')
            ->assertJsonCount(2, 'data.member_division');

        $anaMember = $this->withToken($ownerToken)->getJson("/api/ledgers/{$ledger->id}/analytics?dimension=month&year={$year}&member_id={$member->id}");
        $anaMember->assertStatus(200)
            ->assertJsonPath('data.kpi.total_income', 0)
            ->assertJsonPath('data.kpi.total_expense', 80)
            ->assertJsonPath('data.kpi.transaction_count', 1);

        $anaQuarter = $this->withToken($ownerToken)->getJson("/api/ledgers/{$ledger->id}/analytics?dimension=quarter&year={$year}");
        $anaQuarter->assertStatus(200)->assertJsonCount(4, 'data.trend.labels');

        $anaYear = $this->withToken($ownerToken)->getJson("/api/ledgers/{$ledger->id}/analytics?dimension=year");
        $anaYear->assertStatus(200)->assertJsonPath('data.kpi.total_expense', 200);
    }
}
