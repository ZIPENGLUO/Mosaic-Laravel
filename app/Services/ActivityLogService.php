<?php

namespace App\Services;

use App\Models\ActivityLog;
use Illuminate\Support\Facades\Log;
use Throwable;

class ActivityLogService
{
    /**
     * 写入关键操作审计日志（异常隔离，不影响主业务事务成功返回）。
     */
    public static function record(
        int $ledgerId,
        string $action,
        string $summary,
        ?string $targetType = null,
        ?int $targetId = null,
        array $meta = [],
        ?int $userId = null
    ): void {
        try {
            $actorId = $userId ?? auth()->id();
            ActivityLog::create([
                'ledger_id' => $ledgerId,
                'user_id' => $actorId ? (int) $actorId : null,
                'action' => mb_substr($action, 0, 64),
                'target_type' => $targetType ? mb_substr($targetType, 0, 48) : null,
                'target_id' => $targetId,
                'summary' => mb_substr($summary, 0, 255),
                'meta' => $meta !== [] ? $meta : null,
                'ip_address' => request()?->ip(),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Failed to write activity log', [
                'ledger_id' => $ledgerId,
                'action' => $action,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
