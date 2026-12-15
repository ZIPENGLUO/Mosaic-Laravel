<?php

namespace App\Http\Controllers;

use App\Models\Ledger;
use App\Services\Ai\FinancialAdvisorService;
use Illuminate\Http\Request;

class AiAdvisorController extends Controller
{
    public function __construct(
        protected FinancialAdvisorService $advisor
    ) {}

    /**
     * 获取当前账本的真实 AI 财务诊断与节流规划。
     * GET /api/ledgers/{id}/ai/insights?month=YYYY-MM&refresh=1
     */
    public function insights(Request $request, $id)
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

        $data = $request->validate([
            'month' => ['sometimes', 'date_format:Y-m'],
            'refresh' => ['sometimes', 'boolean'],
        ]);

        $insights = $this->advisor->analyze(
            $ledger,
            $data['month'] ?? null,
            $request->boolean('refresh')
        );

        return response()->json([
            'code' => 200,
            'message' => 'success',
            'data' => $insights,
        ]);
    }
}
