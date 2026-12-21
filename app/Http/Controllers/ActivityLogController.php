<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Ledger;
use Illuminate\Http\Request;

class ActivityLogController extends Controller
{
    /**
     * 分页获取当前账本的关键操作审计日志（支持按动作前缀筛选）。
     * GET /api/ledgers/{id}/activity-logs?action=transaction&per_page=20
     */
    public function index(Request $request, $id)
    {
        $ledger = Ledger::find($id);
        if (! $ledger) {
            return response()->json([
                'code' => 404,
                'message' => '账本不存在',
                'data' => null,
            ], 404);
        }

        $userId = auth()->id();
        if ($ledger->owner_id !== $userId && ! $ledger->hasMember($userId)) {
            return response()->json([
                'code' => 403,
                'message' => '你不是该账本成员，无权访问',
                'data' => null,
            ], 403);
        }

        $query = ActivityLog::query()
            ->where('ledger_id', $ledger->id)
            ->with('user:id,name,avatar');

        if ($request->filled('action')) {
            $prefix = trim((string) $request->query('action'));
            if ($prefix !== '' && $prefix !== 'all') {
                $query->where('action', 'like', $prefix . '%');
            }
        }

        $perPage = min(max($request->integer('per_page', 20), 1), 50);
        $paginator = $query->orderByDesc('id')->paginate($perPage);

        return response()->json([
            'code' => 200,
            'message' => 'success',
            'data' => $paginator->toArray(),
        ]);
    }
}
