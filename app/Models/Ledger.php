<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Ledger extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'currency', 'owner_id', 'type', 'is_shared'];

    protected $casts = [
        'is_shared' => 'boolean',
    ];

    public function isTeam(): bool
    {
        return $this->type === 'team';
    }

    public function isSharedTeam(): bool
    {
        return $this->type === 'team' && (bool) $this->is_shared;
    }

    /** 请求内缓存：同一个 Ledger 实例只查一次成员授权与个人账本映射 */
    protected ?array $syncScopeCache = null;

    /**
     * 共享团队账本中，已授权成员的个人账本及其授权起始时间：[个人账本 ID => 授权时间 | null]。
     * 个人账本或非共享团队/项目账本严格隔离，返回空数组。
     *
     * @return array<int, ?string>
     */
    public function personalSyncScopes(): array
    {
        if ($this->syncScopeCache !== null) {
            return $this->syncScopeCache;
        }

        if (! $this->isSharedTeam()) {
            return $this->syncScopeCache = [];
        }

        // user_id => 授权时间
        $consents = $this->members()
            ->where('sync_personal', true)
            ->pluck('sync_consented_at', 'user_id')
            ->all();

        if (empty($consents)) {
            return $this->syncScopeCache = [];
        }

        $scopes = [];
        $personalLedgers = self::query()
            ->where('type', 'personal')
            ->whereIn('owner_id', array_keys($consents))
            ->get(['id', 'owner_id']);

        foreach ($personalLedgers as $personal) {
            $since = $consents[$personal->owner_id] ?? null;
            $scopes[(int) $personal->id] = $since ? (string) $since : null;
        }

        return $this->syncScopeCache = $scopes;
    }

    /**
     * 参与汇总的账本 ID：[本账本 ID + 已授权成员的个人账本 ID]。
     *
     * @return int[]
     */
    public function effectiveLedgerIds(): array
    {
        return array_values(array_unique(array_merge(
            [(int) $this->id],
            array_keys($this->personalSyncScopes())
        )));
    }

    /**
     * 动态汇总流水查询器（零物理复制）：供列表、详情、看板、日历、统计与预算统一复用。
     * 成员个人账本的流水只汇总「授权之后发生」的部分（occurred_at >= sync_consented_at），
     * 加入共享账本之前的历史个人收支不会被公开。
     */
    public function effectiveTransactions()
    {
        $ledgerId = (int) $this->id;
        $scopes = $this->personalSyncScopes();

        if (empty($scopes)) {
            return Transaction::query()->where('transactions.ledger_id', $ledgerId);
        }

        return Transaction::query()->where(static function ($q) use ($ledgerId, $scopes) {
            $q->where('transactions.ledger_id', $ledgerId);
            foreach ($scopes as $personalId => $since) {
                $q->orWhere(static function ($w) use ($personalId, $since) {
                    $w->where('transactions.ledger_id', $personalId);
                    if ($since !== null) {
                        $w->where('transactions.occurred_at', '>=', $since);
                    }
                });
            }
        });
    }

    /** 账本所有者：ledgers.owner_id → users.id（唯一能改/删账本本身的人） */
    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** 账本成员：ledger_members.ledger_id → ledgers.id（含 owner 自己那一行） */
    public function members()
    {
        return $this->hasMany(LedgerMember::class);
    }

    /** 流水：transactions.ledger_id → ledgers.id */
    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    /** 附件：attachments.ledger_id → ledgers.id */
    public function attachments()
    {
        return $this->hasMany(Attachment::class);
    }

    /** 预算：budgets.ledger_id → ledgers.id */
    public function budgets()
    {
        return $this->hasMany(Budget::class);
    }

    /** 周期性收支规则：recurring_rules.ledger_id → ledgers.id */
    public function recurringRules()
    {
        return $this->hasMany(RecurringRule::class);
    }

    /** 财务日历日程提醒：calendar_events.ledger_id → ledgers.id */
    public function calendarEvents()
    {
        return $this->hasMany(CalendarEvent::class);
    }

    /** 某个用户是不是这个账本的成员（用于权限判断，单条查询） */
    public function hasMember(int $userId): bool
    {
        return $this->members()->where('user_id', $userId)->exists();
    }

    /** 某个用户在这个账本里的角色（不是成员则返回 null） */
    public function roleOf(int $userId): ?string
    {
        return $this->members()->where('user_id', $userId)->value('role');
    }
}
