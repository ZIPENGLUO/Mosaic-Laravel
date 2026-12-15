<?php

namespace App\Services\Ai;

use App\Models\Ledger;
use App\Services\BudgetService;
use App\Services\Ocr\ReceiptRedactor;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class FinancialAdvisorService
{
    public function __construct(
        protected OpenAiCompatibleClient $client,
        protected BudgetService $budgetService,
        protected ReceiptRedactor $redactor
    ) {}

    /**
     * 基于账本真实聚合统计与预算数据生成财务健康诊断和节流建议。
     * 按数据指纹缓存 6 小时，新增流水或预算变更自动失效；模型异常时平滑降级为规则引擎结论。
     */
    public function analyze(Ledger $ledger, ?string $requestedMonth = null, bool $forceRefresh = false): array
    {
        $analyzedMonth = $this->resolveTargetMonth($ledger, $requestedMonth);
        $snapshot = $this->buildSnapshot($ledger, $analyzedMonth);
        $fingerprint = md5(json_encode($snapshot, JSON_UNESCAPED_UNICODE) ?: '');
        $cacheKey = "ai:advisor:{$ledger->id}:{$analyzedMonth}:{$fingerprint}";

        if (! $forceRefresh) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                $cached['cached'] = true;

                return $cached;
            }
        }

        if (($snapshot['window_tx_count'] ?? 0) === 0) {
            return [
                'analyzed_month' => $analyzedMonth,
                'headline' => '当前账本近 3 个月暂无流水记录，先记一笔或扫描小票即可生成个性化 AI 诊断。',
                'health_level' => '稳健',
                'home_tips' => [
                    ['tag' => '快速上手', 'icon' => 'add_card', 'content' => '点击顶部“快速记账”或上传小票/PDF 发票，系统将自动统计收支与分类结构。'],
                    ['tag' => '预算护航', 'icon' => 'track_changes', 'content' => '可在左侧「预算执行监控」设置月度总预算与警戒线，超支前自动站内提醒。'],
                ],
                'fluctuation_analysis' => '近 3 个月尚无足够交易记录，录入日常消费与收入后即可追踪月度环比波动。',
                'fixed_expense_review' => '暂无周期性商户或高频订阅账单，记账满一周后将自动识别固定支出。',
                'savings_forecast' => '待产生真实收支后，结合预算配置与储蓄率为您推算月度结余趋势。',
                'action_items' => [
                    '上传 1 张日常小票或 PDF 电子发票体验智能识别入账',
                    '配置本月总预算，开启 80% 警戒与超支提醒',
                ],
                'source' => 'rule_empty',
                'model' => null,
                'provider' => null,
                'cached' => false,
                'generated_at' => Carbon::now()->toIso8601String(),
            ];
        }

        try {
            $llmRes = $this->callLlm($snapshot);
            $result = array_merge($llmRes['data'], [
                'analyzed_month' => $analyzedMonth,
                'source' => 'llm',
                'model' => $llmRes['model'],
                'provider' => $llmRes['provider'],
                'cached' => false,
                'generated_at' => Carbon::now()->toIso8601String(),
            ]);
            Cache::put($cacheKey, $result, now()->addHours(6));

            return $result;
        } catch (Throwable $e) {
            Log::warning('AI financial advisor degraded to rule fallback', [
                'ledger_id' => $ledger->id,
                'month' => $analyzedMonth,
                'error' => $e->getMessage(),
            ]);

            return $this->buildRuleFallback($snapshot, $analyzedMonth);
        }
    }

    private function resolveTargetMonth(Ledger $ledger, ?string $requestedMonth): string
    {
        if ($requestedMonth !== null && preg_match('/^\d{4}-\d{2}$/', $requestedMonth) === 1) {
            return $requestedMonth;
        }

        $currentStart = Carbon::today()->startOfMonth();
        $currentEnd = $currentStart->copy()->addMonth();
        $hasCurrentMonth = $ledger->transactions()
            ->where('occurred_at', '>=', $currentStart)
            ->where('occurred_at', '<', $currentEnd)
            ->exists();

        if ($hasCurrentMonth) {
            return $currentStart->format('Y-m');
        }

        $latestOccurred = $ledger->transactions()
            ->where('occurred_at', '<', $currentEnd)
            ->max('occurred_at');

        if ($latestOccurred) {
            return Carbon::parse($latestOccurred)->format('Y-m');
        }

        return $currentStart->format('Y-m');
    }

    private function buildSnapshot(Ledger $ledger, string $month): array
    {
        $targetStart = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $targetEnd = $targetStart->copy()->addMonth();
        $prevStart = $targetStart->copy()->subMonth();
        $windowStart = $targetStart->copy()->subMonths(2);

        $windowTxCount = $ledger->transactions()
            ->where('occurred_at', '>=', $windowStart)
            ->where('occurred_at', '<', $targetEnd)
            ->count();

        $summarizeRange = function (Carbon $start, Carbon $end) use ($ledger): array {
            $q = $ledger->transactions()->where('occurred_at', '>=', $start)->where('occurred_at', '<', $end);
            $income = round((float) (clone $q)->where('type', 'income')->sum('amount'), 2);
            $expense = round((float) (clone $q)->where('type', 'expense')->sum('amount'), 2);
            $txCount = (clone $q)->count();
            $savingsRate = $income > 0 ? round((($income - $expense) / $income) * 100, 1) : null;

            return [
                'income' => $income,
                'expense' => $expense,
                'net' => round($income - $expense, 2),
                'savings_rate' => $savingsRate,
                'tx_count' => $txCount,
            ];
        };

        $curStats = $summarizeRange($targetStart, $targetEnd);
        $prevStats = $summarizeRange($prevStart, $targetStart);

        $momChangePct = $prevStats['expense'] > 0
            ? round((($curStats['expense'] - $prevStats['expense']) / $prevStats['expense']) * 100, 1)
            : null;

        $trend3m = [];
        for ($i = 2; $i >= 0; $i--) {
            $mStart = $targetStart->copy()->subMonths($i);
            $mEnd = $mStart->copy()->addMonth();
            $s = $summarizeRange($mStart, $mEnd);
            $trend3m[] = array_merge(['month' => $mStart->format('Y-m')], $s);
        }

        $topCats = $ledger->transactions()
            ->where('transactions.type', 'expense')
            ->where('transactions.occurred_at', '>=', $targetStart)
            ->where('transactions.occurred_at', '<', $targetEnd)
            ->leftJoin('categories as c', 'c.id', '=', 'transactions.category_id')
            ->leftJoin('categories as p', 'p.id', '=', 'c.parent_id')
            ->selectRaw("COALESCE(p.name, c.name, '未分类') as name, SUM(transactions.amount) as total, COUNT(*) as cnt")
            ->groupByRaw("COALESCE(p.name, c.name, '未分类')")
            ->orderByDesc('total')
            ->limit(6)
            ->get()
            ->map(fn ($r) => [
                'name' => $r->name,
                'amount' => round((float) $r->total, 2),
                'count' => (int) $r->cnt,
                'share_pct' => $curStats['expense'] > 0 ? round(((float) $r->total / $curStats['expense']) * 100, 1) : 0.0,
            ])
            ->values()
            ->all();

        $recurringMerchants = $ledger->transactions()
            ->where('type', 'expense')
            ->where('occurred_at', '>=', $windowStart)
            ->where('occurred_at', '<', $targetEnd)
            ->whereNotNull('merchant')
            ->where('merchant', '!=', '')
            ->selectRaw('merchant, COUNT(*) as freq, SUM(amount) as total_amt, AVG(amount) as avg_amt')
            ->groupBy('merchant')
            ->havingRaw('COUNT(*) >= 2')
            ->orderByDesc('freq')
            ->orderByDesc('total_amt')
            ->limit(5)
            ->get()
            ->map(function ($r) {
                $safeName = $this->redactor->redact((string) $r->merchant)['redacted_text'];

                return [
                    'merchant' => mb_substr($safeName, 0, 32),
                    'count' => (int) $r->freq,
                    'avg_amount' => round((float) $r->avg_amt, 2),
                    'total_amount' => round((float) $r->total_amt, 2),
                ];
            })
            ->values()
            ->all();

        $budget = $this->budgetService->summarizeMonth($ledger, $month);

        return [
            'ledger_name' => $ledger->name,
            'currency' => $ledger->currency,
            'analyzed_month' => $month,
            'prev_month' => $prevStart->format('Y-m'),
            'window_tx_count' => $windowTxCount,
            'current_month' => $curStats,
            'previous_month' => $prevStats,
            'mom_expense_change_pct' => $momChangePct,
            'trend_3m' => $trend3m,
            'top_categories' => $topCats,
            'recurring_merchants' => $recurringMerchants,
            'budget' => [
                'overall' => $budget['overall'],
                'categories' => array_slice($budget['categories'], 0, 6),
                'peace_score' => $budget['peace_score'],
            ],
        ];
    }

    /**
     * @return array{data: array<string, mixed>, model: string, provider: string}
     */
    private function callLlm(array $snapshot): array
    {
        $systemPrompt = implode("\n", [
            '你是「Mosic 家庭智能财务管家」的 AI 财务诊断顾问。请严格基于用户提供的脱敏聚合账本数据（禁止捏造未出现的数字或商户），输出客观、简洁、可落地的中文家庭财务诊断，且只返回单个合法 JSON 对象（不要包含 Markdown 代码块）。',
            'JSON schema：',
            '{',
            '  "headline": "一句话总结本月收支/预算健康状态（<=45字）",',
            '  "health_level": "充裕 | 稳健 | 警戒 | 需节流",',
            '  "home_tips": [',
            '    {"tag": "短标签(4字内)", "icon": "lightbulb|savings|trending_up|warning", "content": "结合真实金额与分类的具体提示(<=55字)"}',
            '  ],',
            '  "fluctuation_analysis": "消费波动分析：结合近3月走势、上月环比与Top支出分类解读波动原因(50~110字)",',
            '  "fixed_expense_review": "固定与高频支出识别：结合高频商户或大额民生分类给出优化建议(50~110字)",',
            '  "savings_forecast": "储蓄与预算目标预测：结合实际储蓄率、净结余或预算执行率给出下阶段展望(50~110字)",',
            '  "action_items": ["可执行节流/记账动作1", "可执行动作2", "可执行动作3"]',
            '}',
            '要求：home_tips 返回 3 条；action_items 返回 2~3 条；不要臆测未提供的数据。',
        ]);

        $userPrompt = '脱敏账本统计快照 JSON：' . "\n" . (json_encode($snapshot, JSON_UNESCAPED_UNICODE) ?: '{}');

        $res = $this->client->chatJson([
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userPrompt],
        ], false);

        return [
            'data' => $this->normalizeLlmOutput($res['data'], $snapshot),
            'model' => $res['model'],
            'provider' => $res['provider'],
        ];
    }

    private function normalizeLlmOutput(array $raw, array $snapshot): array
    {
        $fallback = $this->buildRuleFallback($snapshot, $snapshot['analyzed_month']);

        $allowedLevels = ['充裕', '稳健', '警戒', '需节流'];
        $healthLevel = in_array($raw['health_level'] ?? '', $allowedLevels, true)
            ? (string) $raw['health_level']
            : $fallback['health_level'];

        $headline = trim((string) ($raw['headline'] ?? ''));
        if ($headline === '') {
            $headline = $fallback['headline'];
        }

        $allowedIcons = ['lightbulb', 'savings', 'trending_up', 'warning', 'verified_user', 'subscriptions'];
        $homeTips = [];
        if (is_array($raw['home_tips'] ?? null)) {
            foreach (array_slice($raw['home_tips'], 0, 4) as $tip) {
                if (! is_array($tip)) {
                    continue;
                }
                $content = trim((string) ($tip['content'] ?? ''));
                if ($content === '') {
                    continue;
                }
                $tag = mb_substr(trim((string) ($tip['tag'] ?? '洞察')) ?: '洞察', 0, 8);
                $icon = in_array($tip['icon'] ?? '', $allowedIcons, true) ? (string) $tip['icon'] : 'lightbulb';
                $homeTips[] = [
                    'tag' => $tag,
                    'icon' => $icon,
                    'content' => mb_substr($content, 0, 120),
                ];
            }
        }
        if ($homeTips === []) {
            $homeTips = $fallback['home_tips'];
        }

        $fluctuation = trim((string) ($raw['fluctuation_analysis'] ?? '')) ?: $fallback['fluctuation_analysis'];
        $fixedReview = trim((string) ($raw['fixed_expense_review'] ?? '')) ?: $fallback['fixed_expense_review'];
        $savingsForecast = trim((string) ($raw['savings_forecast'] ?? '')) ?: $fallback['savings_forecast'];

        $actions = [];
        if (is_array($raw['action_items'] ?? null)) {
            foreach (array_slice($raw['action_items'], 0, 4) as $act) {
                $txt = trim((string) $act);
                if ($txt !== '') {
                    $actions[] = mb_substr($txt, 0, 60);
                }
            }
        }
        if ($actions === []) {
            $actions = $fallback['action_items'];
        }

        return [
            'headline' => mb_substr($headline, 0, 120),
            'health_level' => $healthLevel,
            'home_tips' => $homeTips,
            'fluctuation_analysis' => mb_substr($fluctuation, 0, 260),
            'fixed_expense_review' => mb_substr($fixedReview, 0, 260),
            'savings_forecast' => mb_substr($savingsForecast, 0, 260),
            'action_items' => $actions,
        ];
    }

    private function buildRuleFallback(array $snapshot, string $month): array
    {
        $cur = $snapshot['current_month'];
        $prev = $snapshot['previous_month'];
        $top = $snapshot['top_categories'][0] ?? null;
        $mom = $snapshot['mom_expense_change_pct'];
        $budgetOverall = $snapshot['budget']['overall'] ?? null;
        $recurring = $snapshot['recurring_merchants'];

        $healthLevel = '稳健';
        if (is_array($budgetOverall) && ($budgetOverall['status'] ?? '') === 'exceeded') {
            $healthLevel = '需节流';
        } elseif ((is_array($budgetOverall) && ($budgetOverall['status'] ?? '') === 'warning') || ($cur['savings_rate'] !== null && $cur['savings_rate'] < 15)) {
            $healthLevel = '警戒';
        } elseif ($cur['savings_rate'] !== null && $cur['savings_rate'] >= 35) {
            $healthLevel = '充裕';
        }

        $topSummary = $top
            ? "最大开支为「{$top['name']}」（¥{$top['amount']}，占 {$top['share_pct']}%）"
            : '支出分布较为分散';

        $headline = "{$month} 累计支出 ¥{$cur['expense']}，净结余 ¥{$cur['net']}，{$topSummary}。";

        $fluctuation = $mom !== null
            ? ($mom >= 0
                ? "{$month} 支出 ¥{$cur['expense']}，较上月（¥{$prev['expense']}）上升 {$mom}%，主要集中在{$topSummary}。"
                : "{$month} 支出 ¥{$cur['expense']}，较上月（¥{$prev['expense']}）下降 " . abs($mom) . "%，消费节奏有所收敛。")
            : "{$month} 累计支出 ¥{$cur['expense']}（共 {$cur['tx_count']} 笔），{$topSummary}。";

        if ($recurring !== []) {
            $firstRec = $recurring[0];
            $fixedReview = "近 3 个月高频消费商户「{$firstRec['merchant']}」累计 {$firstRec['count']} 笔（均价 ¥{$firstRec['avg_amount']}），建议核对是否为可优化的固定习惯或订阅支出。";
        } else {
            $fixedReview = '近 3 个月暂未发现同一商户多次重复扣款，日常消费以单次采买为主，可在大类上控制非刚需占比。';
        }

        if ($cur['savings_rate'] !== null) {
            $savingsForecast = "本月储蓄率为 {$cur['savings_rate']}%（净结余 ¥{$cur['net']}），" . ($cur['savings_rate'] >= 30 ? '保持当前储蓄节奏有助于稳步扩充应急储备。' : '建议针对占比最高大类设置上限以提升结余率。');
        } else {
            $savingsForecast = "本月暂未录入收入流水，累计支出 ¥{$cur['expense']}；补充工资/入账记录后可精准测算储蓄率。";
        }

        $tips = [
            ['tag' => '结构重点', 'icon' => 'lightbulb', 'content' => $top ? "{$top['name']}占本月总支出 {$top['share_pct']}%（¥{$top['amount']}），优先关注该大类波动。" : "本月累计记账 {$cur['tx_count']} 笔，支出结构平稳。"],
            ['tag' => '预算进度', 'icon' => 'savings', 'content' => is_array($budgetOverall) ? "月度总预算已执行 {$budgetOverall['percent']}%，剩余可用 ¥{$budgetOverall['remaining']}。" : "当前未设置月度总预算，建议按近期月均支出设定上限。"],
            ['tag' => '结余态势', 'icon' => 'trending_up', 'content' => $cur['savings_rate'] !== null ? "当前储蓄率 {$cur['savings_rate']}%，本月净结余 ¥{$cur['net']}。" : "本月累计支出 ¥{$cur['expense']}，别忘了录入本月收入。"],
        ];

        return [
            'analyzed_month' => $month,
            'headline' => $headline,
            'health_level' => $healthLevel,
            'home_tips' => $tips,
            'fluctuation_analysis' => $fluctuation,
            'fixed_expense_review' => $fixedReview,
            'savings_forecast' => $savingsForecast,
            'action_items' => [
                $top ? "为「{$top['name']}」设置月度预算上限并开启 80% 警戒" : '完善一级分类预算以实现分项管控',
                '每周日复盘 1 次大额流水与高频商户账单',
            ],
            'source' => 'fallback_rule',
            'model' => null,
            'provider' => null,
            'cached' => false,
            'generated_at' => Carbon::now()->toIso8601String(),
        ];
    }
}
