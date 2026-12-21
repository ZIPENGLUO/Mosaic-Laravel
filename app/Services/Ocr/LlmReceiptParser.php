<?php

namespace App\Services\Ocr;

use App\Models\Category;
use App\Services\Ai\OpenAiCompatibleClient;
use Carbon\Carbon;
use Throwable;

class LlmReceiptParser
{
    public function __construct(
        protected OpenAiCompatibleClient $client
    ) {}

    /**
     * 基于脱敏后的 OCR 文本，调用大模型并约束在系统真实二级分类内输出结构化字段。
     *
     * @return array<string, mixed>
     */
    public function parse(string $redactedText, string $originalName = ''): array
    {
        $leaves = Category::query()
            ->whereNotNull('parent_id')
            ->with('parent:id,name')
            ->orderBy('type')
            ->orderBy('sort_order')
            ->get(['id', 'parent_id', 'name', 'type']);

        $groupedByType = ['expense' => [], 'income' => []];
        $leafById = [];
        $leafByName = [];

        foreach ($leaves as $leaf) {
            $parentName = $leaf->parent?->name ?? '其他';
            $entry = [
                'id' => $leaf->id,
                'name' => $leaf->name,
                'parent' => $parentName,
                'type' => $leaf->type,
            ];
            $groupedByType[$leaf->type][$parentName][] = $leaf->id . ':' . $leaf->name;
            $leafById[$leaf->id] = $entry;
            $leafByName[$leaf->type . ':' . $leaf->name] = $entry;
        }

        $formatCatalog = static function (array $groups): string {
            $parts = [];
            foreach ($groups as $parentName => $items) {
                $parts[] = $parentName . '(' . implode(',', $items) . ')';
            }

            return implode(' | ', $parts);
        };

        $expenseCatalog = $formatCatalog($groupedByType['expense']);
        $incomeCatalog = $formatCatalog($groupedByType['income']);
        $nowStr = Carbon::now('Asia/Shanghai')->format('Y-m-d H:i:s');

        $systemPrompt = implode("\n", [
            '你是家庭财务记账系统的智能票据结构化提取助手。请根据脱敏后的票据 OCR 文本，严格提取记账字段，并只输出一个 JSON 对象，不要包含 Markdown 代码块或任何多余解释。',
            '可用二级分类（格式：大类(id:子类,...)，必须选择真实整数 id，且 type 需一致）：',
            '支出(expense): ' . ($expenseCatalog !== '' ? $expenseCatalog : '无'),
            '收入(income): ' . ($incomeCatalog !== '' ? $incomeCatalog : '无'),
            '当前服务器时间：' . $nowStr,
            'JSON schema：',
            '{"type":"expense","merchant":"商户名称或收款方","amount":68.50,"occurred_at":"YYYY-MM-DD HH:MM:SS","category_id":12,"payment_method_hint":"微信支付/支付宝/银行卡/现金/未知","items":[{"name":"商品或明细","qty":1,"price":68.50}],"note":"简短消费说明","confidence":0.90}',
            '规则：',
            '1. type 只能是 "expense" 或 "income"。',
            '2. amount 必须是最终实付/合计数字（扣除红包/优惠，不含符号），无法确定填 null。',
            '3. occurred_at 规范为 "YYYY-MM-DD HH:MM:SS"；仅有日期补 "12:00:00"；无日期填 null。',
            '4. category_id 必须是上述列表中的真实整数 id，无法判断填 null。',
            '5. confidence 为 0~1 小数。',
        ]);

        $userPrompt = "原始文件名：" . ($originalName !== '' ? $originalName : 'receipt') . "\n\n脱敏后的票据 OCR 文本：\n" . $redactedText;

        $res = $this->client->chatJson([
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userPrompt],
        ], false, ['max_tokens' => 600]);

        return $this->normalize($res['data'], $leafById, $leafByName, $res['model'], $res['provider']);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<int, array{id: int, name: string, parent: string, type: string}>  $leafById
     * @param  array<string, array{id: int, name: string, parent: string, type: string}>  $leafByName
     * @return array<string, mixed>
     */
    protected function normalize(array $raw, array $leafById, array $leafByName, string $model, string $provider): array
    {
        $type = ($raw['type'] ?? 'expense') === 'income' ? 'income' : 'expense';

        $merchant = trim((string) ($raw['merchant'] ?? ''));
        $merchant = $merchant !== '' ? mb_substr($merchant, 0, 80) : null;

        $amount = null;
        if (isset($raw['amount']) && is_numeric($raw['amount'])) {
            $val = round((float) $raw['amount'], 2);
            if ($val > 0 && $val < 100000000) {
                $amount = $val;
            }
        }

        $occurredAt = null;
        if (! empty($raw['occurred_at']) && is_string($raw['occurred_at'])) {
            try {
                $occurredAt = Carbon::parse($raw['occurred_at'], 'Asia/Shanghai')->format('Y-m-d H:i:s');
            } catch (Throwable) {
                $occurredAt = null;
            }
        }

        $categoryId = null;
        $categoryName = null;
        $rawCatId = isset($raw['category_id']) && is_numeric($raw['category_id']) ? (int) $raw['category_id'] : null;

        if ($rawCatId !== null && isset($leafById[$rawCatId])) {
            $matched = $leafById[$rawCatId];
            if ($matched['type'] === $type) {
                $categoryId = $matched['id'];
                $categoryName = $matched['parent'] !== '' ? ($matched['parent'] . ' · ' . $matched['name']) : $matched['name'];
            }
        }

        if ($categoryId === null && ! empty($raw['category_name']) && is_string($raw['category_name'])) {
            $key = $type . ':' . trim($raw['category_name']);
            if (isset($leafByName[$key])) {
                $matched = $leafByName[$key];
                $categoryId = $matched['id'];
                $categoryName = $matched['parent'] !== '' ? ($matched['parent'] . ' · ' . $matched['name']) : $matched['name'];
            }
        }

        $items = [];
        if (is_array($raw['items'] ?? null)) {
            foreach (array_slice($raw['items'], 0, 20) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $itemName = trim((string) ($item['name'] ?? ''));
                if ($itemName === '') {
                    continue;
                }
                $qty = isset($item['qty']) && is_numeric($item['qty']) ? max(0.01, round((float) $item['qty'], 2)) : 1;
                $price = isset($item['price']) && is_numeric($item['price']) ? round((float) $item['price'], 2) : 0.0;
                $items[] = [
                    'name' => mb_substr($itemName, 0, 60),
                    'qty' => $qty,
                    'price' => $price,
                ];
            }
        }

        $note = trim((string) ($raw['note'] ?? ''));
        if ($note === '' && $merchant !== null) {
            $note = $merchant;
        }
        $note = $note !== '' ? mb_substr($note, 0, 180) : '';

        $paymentHint = trim((string) ($raw['payment_method_hint'] ?? ''));
        $confidence = isset($raw['confidence']) && is_numeric($raw['confidence'])
            ? max(0.0, min(1.0, round((float) $raw['confidence'], 2)))
            : 0.78;

        return [
            'type' => $type,
            'merchant' => $merchant,
            'amount' => $amount,
            'occurred_at' => $occurredAt,
            'category_id' => $categoryId,
            'category_name' => $categoryName,
            'payment_method_hint' => $paymentHint !== '' ? mb_substr($paymentHint, 0, 40) : null,
            'items' => $items,
            'note' => $note,
            'confidence' => $confidence,
            'llm_model' => $model,
            'llm_provider' => $provider,
        ];
    }
}
