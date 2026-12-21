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
        [$binaryContent, $safeMime] = $this->downscaleIfNeeded($binaryContent, $mimeType);
        $dataUrl = 'data:' . $safeMime . ';base64,' . base64_encode($binaryContent);

        $messages = [
            [
                'role' => 'system',
                'content' => '你是高精度票据 OCR 识别引擎。请逐行忠实转录图片中的全部可见文字（商户名称、消费时间、商品明细、单价数量、优惠折扣、实付/合计金额、支付方式、发票号码等），不要编造未出现的字段，直接按原顺序逐行输出纯文本，不要使用 Markdown 代码块或任何解释。',
            ],
            [
                'role' => 'user',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => '请按原顺序逐行转录这张票据/支付凭证/发票中的所有文字：',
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

        $res = $this->client->chat($messages, true, ['max_tokens' => 1024]);
        $content = trim($res['content']);

        // 兼容模型偶尔仍返回 JSON 对象的情况；默认直接按纯文本处理避免双倍输出 token
        $decoded = OpenAiCompatibleClient::decodeJsonObject($content);
        if (is_array($decoded) && (isset($decoded['raw_text']) || isset($decoded['lines']))) {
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
                : 0.90;
        } else {
            $cleaned = preg_replace('/^```(?:text|markdown)?\s*/i', '', $content) ?? $content;
            $cleaned = preg_replace('/\s*```$/', '', $cleaned) ?? $cleaned;
            $rawText = trim($cleaned);
            $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $rawText) ?: [])));
            $confidence = count($lines) >= 3 ? 0.90 : 0.85;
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

    /**
     * 若本机启用了 GD 且图片最长边超过 1280px，则等比缩放并压缩为 JPEG 以减少上传体积与视觉 token。
     *
     * @return array{0: string, 1: string}
     */
    protected function downscaleIfNeeded(string $binaryContent, string $mimeType): array
    {
        $safeMime = in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)
            ? $mimeType
            : 'image/png';

        if (! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
            return [$binaryContent, $safeMime];
        }

        $info = @getimagesizefromstring($binaryContent);
        if (! is_array($info)) {
            return [$binaryContent, $safeMime];
        }

        $width = (int) ($info[0] ?? 0);
        $height = (int) ($info[1] ?? 0);
        $maxEdge = max($width, $height);
        if ($width <= 0 || $height <= 0 || $maxEdge <= 1280) {
            return [$binaryContent, $safeMime];
        }

        $src = @imagecreatefromstring($binaryContent);
        if ($src === false) {
            return [$binaryContent, $safeMime];
        }

        $scale = 1280 / $maxEdge;
        $newW = max(100, (int) round($width * $scale));
        $newH = max(100, (int) round($height * $scale));
        $dst = imagecreatetruecolor($newW, $newH);
        if ($dst === false) {
            imagedestroy($src);

            return [$binaryContent, $safeMime];
        }

        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefill($dst, 0, 0, $white);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $width, $height);

        ob_start();
        imagejpeg($dst, null, 85);
        $resized = ob_get_clean();

        imagedestroy($src);
        imagedestroy($dst);

        if (is_string($resized) && $resized !== '') {
            return [$resized, 'image/jpeg'];
        }

        return [$binaryContent, $safeMime];
    }
}
