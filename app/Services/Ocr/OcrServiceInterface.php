<?php

namespace App\Services\Ocr;

interface OcrServiceInterface
{
    /**
     * 对票据图片执行文字识别，返回统一格式的识别文本与元信息。
     *
     * @return array{raw_text: string, lines: array<int, string>, confidence: float, engine: string, model: string}
     */
    public function recognize(string $binaryContent, string $mimeType, string $originalName = ''): array;
}
