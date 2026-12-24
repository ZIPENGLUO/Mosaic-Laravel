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

    /**
     * 共享团队账本（type=team 且 is_shared=true）返回 [本账本 ID + 已授权同步成员的个人账本 ID]；
     * 个人账本或非共享团队/项目账本严格隔离，仅返回 [本账本 ID]。
     *
     * @return int[]
     */
    public function effectiveLedgerIds(): array
    {
        if (! $this->isSharedTeam()) {
            return [(int) $this->id];
        }

        $syncedUserIds = $this->members()
            ->where('sync_personal', true)
            ->pluck('user_id')
            ->all();

        if (empty($syncedUserIds)) {
            return [(int) $this->id];
        }

        $personalLedgerIds = self::query()
            ->where('type', 'personal')
            ->whereIn('owner_id', $syncedUserIds)
            ->pluck('id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        return array_values(array_unique(array_merge([(int) $this->id], $personalLedgerIds)));
    }

    /**
     * 动态汇总流水查询器（零物理复制）：供列表、看板、日历、统计与预算统一复用。
     */
    public function effectiveTransactions()
    {
        return Transaction::query()->whereIn('transactions.ledger_id', $this->effectiveLedgerIds());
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
