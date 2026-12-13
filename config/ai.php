<?php

$parseKeys = static function (?string $raw): array {
    if ($raw === null || trim($raw) === '') {
        return [];
    }

    return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn ($v) => $v !== ''));
};

$primaryKeys = $parseKeys(env('AI_API_KEYS', env('AI_API_KEY', '')));
$fallbackKeys = $parseKeys(env('AI_FALLBACK_API_KEYS', env('AI_FALLBACK_API_KEY', '')));

return [
    'driver' => env('AI_DRIVER', 'modelscope'),
    'base_url' => rtrim((string) env('AI_BASE_URL', 'https://api-inference.modelscope.cn/v1'), '/'),
    'api_keys' => $primaryKeys,
    'vision_model' => env('AI_VISION_MODEL', 'Qwen/Qwen4-35B-A3B'),
    'text_model' => env('AI_TEXT_MODEL', 'Qwen/Qwen4-35B-A3B'),
    'timeout' => (int) env('AI_TIMEOUT', 35),
    'ca_bundle' => env('AI_CA_BUNDLE', ''),

    'fallback' => [
        'base_url' => rtrim((string) env('AI_FALLBACK_BASE_URL', ''), '/'),
        'api_keys' => $fallbackKeys,
        'vision_model' => env('AI_FALLBACK_VISION_MODEL', ''),
        'text_model' => env('AI_FALLBACK_TEXT_MODEL', ''),
        'timeout' => (int) env('AI_FALLBACK_TIMEOUT', env('AI_TIMEOUT', 35)),
    ],
];
