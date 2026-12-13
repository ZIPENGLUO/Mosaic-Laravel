<?php

namespace App\Services\Ocr;

use App\Services\Ai\OpenAiCompatibleClient;
use RuntimeException;

class VisionLlmOcrService implements OcrServiceInterface
{
    public function __construct(
        protected OpenAiCompatibleClient $client
    ) {}

    public function recognize(string $binaryContent, string $mimeType, string $originalName = ''): array
    {
        $safeMime = in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)
            ? $mimeType
            : 'image/png';
        $dataUrl = 'data:' . $safeMime . ';base64,' . base64_encode($binaryContent);

        $messages = [
            [
                'role' => 'system',
                'content' => '你是高精度票据 OCR 识别引擎。请逐行忠实转录图片中的全部可见文字（商户名称、消费时间、商品明细、单价数量、优惠折扣、实付/合计金额、支付方式、发票号码等），不要自行编造未出现的字段。严格输出 JSON 对象，格式为：{"raw_text":"完整多行文本","lines":["第1行","第2行"],"confidence":0.95}',
            ],
            [
                'role' => 'user',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => '请识别这张票据/支付凭证/发票图片中的所有文字并按 JSON 返回：',
                    ],
                    [
                        'type' => 'image_url',
                        'image_url' => [
                            'url' => $dataUrl,
                        ],
                    ],
                ],
            ],
        ];

        $res = $this->client->chat($messages, true);
        $decoded = OpenAiCompatibleClient::decodeJsonObject($res['content']);

        if (is_array($decoded)) {
            $lines = array_values(array_filter(array_map(
                static fn ($line) => trim((string) $line),
                is_array($decoded['lines'] ?? null) ? $decoded['lines'] : []
            ), static fn ($line) => $line !== ''));

            $rawText = trim((string) ($decoded['raw_text'] ?? ''));
            if ($rawText === '' && $lines !== []) {
                $rawText = implode("\n", $lines);
            }
            if ($lines === [] && $rawText !== '') {
                $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $rawText) ?: [])));
            }

            $confidence = isset($decoded['confidence']) && is_numeric($decoded['confidence'])
                ? max(0.0, min(1.0, round((float) $decoded['confidence'], 2)))
                : 0.88;
        } else {
            // 若模型直接返回了纯文本而不是 JSON，仍保留其作为 raw_text 以提升容错率
            $rawText = trim($res['content']);
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $rawText) ?: [])));
            $confidence = 0.80;
        }

        if ($rawText === '') {
            throw new RuntimeException('视觉 OCR 未从图片中识别到有效文字');
        }

        return [
            'raw_text' => $rawText,
            'lines' => $lines,
            'confidence' => $confidence,
            'engine' => $res['provider'],
            'model' => $res['model'],
        ];
    }
}
