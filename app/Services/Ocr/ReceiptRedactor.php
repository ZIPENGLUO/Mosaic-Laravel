<?php

namespace App\Services\Ocr;

class ReceiptRedactor
{
    /**
     * 对 OCR 原始文本进行本地敏感信息（PII）脱敏处理后再发往大模型。
     *
     * @return array{redacted_text: string, redactions: array<string, int>}
     */
    public function redact(string $text): array
    {
        $counts = [];
        $redacted = $text;

        // 1. 邮箱脱敏
        $redacted = preg_replace_callback(
            '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/u',
            static function (array $m) use (&$counts): string {
                $counts['email'] = ($counts['email'] ?? 0) + 1;

                return '[EMAIL]';
            },
            $redacted
        ) ?? $redacted;

        // 2. 18位身份证号脱敏（注意保留前3后4，排除20位以上数电发票号）
        $redacted = preg_replace_callback(
            '/(?<!\d)[1-9]\d{5}(?:19|20)\d{2}(?:0[1-9]|1[0-2])(?:0[1-9]|[12]\d|3[01])\d{3}[\dXx](?!\d)/u',
            static function (array $m) use (&$counts): string {
                $counts['id_card'] = ($counts['id_card'] ?? 0) + 1;
                $val = $m[0];

                return substr($val, 0, 3) . '***********' . substr($val, -4);
            },
            $redacted
        ) ?? $redacted;

        // 3. 16-19位银行卡/支付卡号脱敏（不误伤14位时间戳与20位发票号码）
        $redacted = preg_replace_callback(
            '/(?<!\d)\d{16,19}(?!\d)/u',
            static function (array $m) use (&$counts): string {
                $counts['bank_card'] = ($counts['bank_card'] ?? 0) + 1;
                $val = $m[0];

                return str_repeat('*', strlen($val) - 4) . substr($val, -4);
            },
            $redacted
        ) ?? $redacted;

        // 4. 11位中国大陆手机号脱敏
        $redacted = preg_replace_callback(
            '/(?<!\d)1[3-9]\d{9}(?!\d)/u',
            static function (array $m) use (&$counts): string {
                $counts['phone'] = ($counts['phone'] ?? 0) + 1;
                $val = $m[0];

                return substr($val, 0, 3) . '****' . substr($val, -4);
            },
            $redacted
        ) ?? $redacted;

        return [
            'redacted_text' => $redacted,
            'redactions' => $counts,
        ];
    }
}
