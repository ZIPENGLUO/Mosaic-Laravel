<?php

namespace App\Services\Ocr;

use Throwable;

class ReceiptParsePipeline
{
    public function __construct(
        protected OcrServiceInterface $ocrService,
        protected ReceiptRedactor $redactor,
        protected LlmReceiptParser $llmParser
    ) {}

    /**
     * 执行完整二阶段流水线：视觉 OCR -> 本地 PII 脱敏 -> 大模型结构化解析（带失败兜底）。
     *
     * @return array{ocr_status: string, ocr_error: ?string, ocr_result: array<string, mixed>}
     */
    public function parse(string $binaryContent, string $mimeType, string $originalName = ''): array
    {
        $startedAt = microtime(true);

        // 第一阶段：视觉 OCR 识别原始文字
        try {
            $ocr = $this->ocrService->recognize($binaryContent, $mimeType, $originalName);
        } catch (Throwable $e) {
            return [
                'ocr_status' => 'failed',
                'ocr_error' => 'OCR 识别阶段失败：' . $e->getMessage(),
                'ocr_result' => [
                    'engine' => config('ai.driver', 'modelscope'),
                    'model' => config('ai.vision_model'),
                    'raw_ocr' => '',
                    'redacted_ocr' => '',
                    'redactions' => [],
                    'parsed' => null,
                    'confidence' => 0.0,
                    'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ],
            ];
        }

        return $this->runStageTwo($ocr, $originalName, $startedAt);
    }

    /**
     * 复用已有 OCR 文本重新执行脱敏 + 大模型解析；若无历史 OCR 文本则从图片重新跑完整流水线。
     *
     * @param  array<string, mixed>  $existingResult
     * @return array{ocr_status: string, ocr_error: ?string, ocr_result: array<string, mixed>}
     */
    public function reparse(?string $rawText, ?string $binaryContent = null, string $mimeType = 'image/png', string $originalName = '', array $existingResult = []): array
    {
        $trimmed = trim((string) $rawText);
        if ($trimmed === '') {
            if ($binaryContent === null || $binaryContent === '') {
                return [
                    'ocr_status' => 'failed',
                    'ocr_error' => '原图与 OCR 文本均不可用，无法重新解析',
                    'ocr_result' => $existingResult,
                ];
            }

            return $this->parse($binaryContent, $mimeType, $originalName);
        }

        $startedAt = microtime(true);
        $ocr = [
            'raw_text' => $trimmed,
            'lines' => array_values(array_filter(array_map('trim', preg_split('/\R/u', $trimmed) ?: []))),
            'confidence' => isset($existingResult['confidence']) && is_numeric($existingResult['confidence'])
                ? (float) $existingResult['confidence']
                : 0.85,
            'engine' => (string) ($existingResult['engine'] ?? config('ai.driver', 'modelscope')),
            'model' => (string) ($existingResult['model'] ?? config('ai.vision_model')),
        ];

        return $this->runStageTwo($ocr, $originalName, $startedAt);
    }

    /**
     * @param  array{raw_text: string, lines: array<int, string>, confidence: float, engine: string, model: string}  $ocr
     * @return array{ocr_status: string, ocr_error: ?string, ocr_result: array<string, mixed>}
     */
    protected function runStageTwo(array $ocr, string $originalName, float $startedAt): array
    {
        $redacted = $this->redactor->redact($ocr['raw_text']);

        try {
            $parsed = $this->llmParser->parse($redacted['redacted_text'], $originalName);
            $combinedConfidence = round(((float) $ocr['confidence'] + (float) ($parsed['confidence'] ?? 0.8)) / 2, 2);

            return [
                'ocr_status' => 'completed',
                'ocr_error' => null,
                'ocr_result' => [
                    'engine' => $ocr['engine'],
                    'model' => $ocr['model'],
                    'raw_ocr' => $ocr['raw_text'],
                    'redacted_ocr' => $redacted['redacted_text'],
                    'redactions' => $redacted['redactions'],
                    'parsed' => $parsed,
                    'confidence' => $combinedConfidence,
                    'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ],
            ];
        } catch (Throwable $e) {
            return [
                'ocr_status' => 'failed',
                'ocr_error' => '大模型语义解析失败（已保留原始 OCR 文本，可手动修正后入账）：' . $e->getMessage(),
                'ocr_result' => [
                    'engine' => $ocr['engine'],
                    'model' => $ocr['model'],
                    'raw_ocr' => $ocr['raw_text'],
                    'redacted_ocr' => $redacted['redacted_text'],
                    'redactions' => $redacted['redactions'],
                    'parsed' => null,
                    'confidence' => (float) $ocr['confidence'],
                    'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ],
            ];
        }
    }
}
