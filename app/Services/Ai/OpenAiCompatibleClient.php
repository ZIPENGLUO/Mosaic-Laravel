<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class OpenAiCompatibleClient
{
    /** 轮询偏移量：跨 Stage 1/Stage 2 或并发调用分散到不同主 Key */
    protected static int $rrOffset = 0;

    /**
     * 调用 OpenAI 兼容 /chat/completions 接口，支持多 Key 与备选服务商自动故障转移及退避重试。
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @param  bool  $vision
     * @param  array<string, mixed>  $extra
     * @return array{content: string, model: string, provider: string, key_index: int}
     */
    public function chat(array $messages, bool $vision = false, array $extra = []): array
    {
        $primary = $this->buildPrimaryCandidates($vision);
        $fallback = $this->buildFallbackCandidates($vision);
        if ($primary === [] && $fallback === []) {
            throw new RuntimeException('未配置 AI API Key（请检查 AI_API_KEYS 环境变量）');
        }

        $errors = [];

        // 第一阶段：优先完成主通道（如国内 ModelScope）自身轮询与 1 次短退避重试，避免瞬态 429 直接切向高延迟海外备选
        if ($primary !== []) {
            $result = $this->attemptPool($primary, [0, 1200000], $messages, $extra, $errors);
            if ($result !== null) {
                return $result;
            }
        }

        // 第二阶段：主通道全部失败后，再回退到备选服务商（如 Cloudflare Workers AI）尝试 1 轮
        if ($fallback !== []) {
            $result = $this->attemptPool($fallback, [0], $messages, $extra, $errors);
            if ($result !== null) {
                return $result;
            }
        }

        throw new RuntimeException('所有 AI 通道均调用失败：' . implode(' | ', $errors));
    }

    /**
     * 在指定候选池内按退避轮次尝试调用，成功返回响应数组，全部失败返回 null 并累积错误。
     *
     * @param  array<int, array{base_url: string, api_key: string, model: string, timeout: int, provider: string, key_index: int, label: string}>  $candidates
     * @param  array<int, int>  $backoffDelaysUs
     * @param  array<int, array<string, mixed>>  $messages
     * @param  array<string, mixed>  $extra
     * @param  array<int, string>  $errors
     * @return array{content: string, model: string, provider: string, key_index: int}|null
     */
    protected function attemptPool(array $candidates, array $backoffDelaysUs, array $messages, array $extra, array &$errors): ?array
    {
        $disabled = [];

        foreach ($backoffDelaysUs as $round => $delayUs) {
            if ($delayUs > 0) {
                usleep($delayUs);
            }

            $roundTransient = false;
            $attemptedInRound = 0;

            foreach ($candidates as $candidate) {
                $label = $candidate['label'];
                if (isset($disabled[$label])) {
                    continue;
                }
                $attemptedInRound++;

                $payload = array_merge([
                    'model' => $candidate['model'],
                    'messages' => $messages,
                    'stream' => false,
                    'temperature' => 0.1,
                    'enable_thinking' => false,
                ], $extra);

                try {
                    $http = Http::withHeaders([
                        'Authorization' => 'Bearer ' . $candidate['api_key'],
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                    ])
                        ->timeout($candidate['timeout'])
                        ->connectTimeout(min(10, $candidate['timeout']));

                    $caBundle = trim((string) config('ai.ca_bundle', ''));
                    if ($caBundle !== '' && is_file($caBundle)) {
                        $http = $http->withOptions(['verify' => $caBundle]);
                    }

                    /** @var Response $response */
                    $response = $http->post($candidate['base_url'] . '/chat/completions', $payload);

                    $status = $response->status();
                    if ($response->successful()) {
                        $json = $response->json();
                        $content = (string) data_get($json, 'choices.0.message.content', '');
                        if (trim($content) === '') {
                            $roundTransient = true;
                            $errors[] = "{$label}(r{$round}) -> AI 返回内容为空";
                            continue;
                        }

                        return [
                            'content' => $content,
                            'model' => $candidate['model'],
                            'provider' => $candidate['provider'],
                            'key_index' => $candidate['key_index'],
                        ];
                    }

                    $apiErr = $this->extractErrorMessage($response);

                    // 参数/图片格式错误（400/422）属于请求本身问题，直接失败不轮询重试
                    if (in_array($status, [400, 422], true)) {
                        throw new RuntimeException("AI 请求参数异常 ({$status}): {$apiErr}");
                    }

                    // 401/403 鉴权失败仅切换下一个候选通道，后续退避轮次不再重试该坏 Key
                    if (in_array($status, [401, 403], true)) {
                        $disabled[$label] = true;
                        $errors[] = "{$label} -> HTTP {$status}: {$apiErr}";
                        continue;
                    }

                    // 429/408/5xx 属于瞬态限流或服务端波动，先切下一个 Key，若全军覆没则进下一退避轮重试
                    if (in_array($status, [408, 429, 500, 502, 503, 504], true)) {
                        $roundTransient = true;
                        $errors[] = "{$label}(r{$round}) -> HTTP {$status}: {$apiErr}";
                        continue;
                    }

                    throw new RuntimeException("AI 服务异常 ({$status}): {$apiErr}");
                } catch (Throwable $e) {
                    $msg = $e->getMessage();
                    if (str_contains($msg, 'AI 请求参数异常')) {
                        throw $e;
                    }
                    $roundTransient = true;
                    $errors[] = "{$label}(r{$round}) -> {$msg}";
                }
            }

            if (! $roundTransient || $attemptedInRound === 0) {
                break;
            }
        }

        return null;
    }

    /**
     * 调用对话接口并提取 JSON 对象。
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @param  bool  $vision
     * @param  array<string, mixed>  $extra
     * @return array{data: array<string, mixed>, content: string, model: string, provider: string, key_index: int}
     */
    public function chatJson(array $messages, bool $vision = false, array $extra = []): array
    {
        $res = $this->chat($messages, $vision, $extra);
        $decoded = self::decodeJsonObject($res['content']);
        if ($decoded === null) {
            throw new RuntimeException('AI 返回结果不是合法 JSON 对象');
        }

        return [
            'data' => $decoded,
            'content' => $res['content'],
            'model' => $res['model'],
            'provider' => $res['provider'],
            'key_index' => $res['key_index'],
        ];
    }

    /**
     * 从文本中容错解析最外层 JSON 对象（去掉 Markdown 代码块围栏）。
     *
     * @return array<string, mixed>|null
     */
    public static function decodeJsonObject(string $raw): ?array
    {
        $cleaned = trim($raw);
        $cleaned = preg_replace('/^```(?:json)?\s*/i', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/\s*```$/', '', $cleaned) ?? $cleaned;
        $cleaned = trim($cleaned);

        $decoded = json_decode($cleaned, true);
        if (is_array($decoded) && Arr::isAssoc($decoded)) {
            return $decoded;
        }

        $firstBrace = strpos($cleaned, '{');
        $lastBrace = strrpos($cleaned, '}');
        if ($firstBrace !== false && $lastBrace !== false && $lastBrace > $firstBrace) {
            $slice = substr($cleaned, $firstBrace, $lastBrace - $firstBrace + 1);
            $decoded = json_decode($slice, true);
            if (is_array($decoded) && Arr::isAssoc($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * 构建主备通道候选队列（主服务商多 Key -> 备选服务商多 Key）。
     *
     * @return array<int, array{base_url: string, api_key: string, model: string, timeout: int, provider: string, key_index: int, label: string}>
     */
    protected function buildCandidates(bool $vision): array
    {
        return array_merge($this->buildPrimaryCandidates($vision), $this->buildFallbackCandidates($vision));
    }

    /**
     * 构建主服务商候选队列（多 Key 轮询）。
     *
     * @return array<int, array{base_url: string, api_key: string, model: string, timeout: int, provider: string, key_index: int, label: string}>
     */
    protected function buildPrimaryCandidates(bool $vision): array
    {
        $candidates = [];
        $driver = (string) config('ai.driver', 'modelscope');
        $baseUrl = rtrim((string) config('ai.base_url', ''), '/');
        $primaryModel = (string) ($vision ? config('ai.vision_model') : config('ai.text_model'));
        $timeout = max(5, (int) config('ai.timeout', 35));
        $primaryKeys = (array) config('ai.api_keys', []);

        if ($baseUrl !== '' && $primaryModel !== '' && $primaryKeys !== []) {
            $count = count($primaryKeys);
            $start = self::$rrOffset % $count;
            self::$rrOffset++;

            for ($i = 0; $i < $count; $i++) {
                $idx = ($start + $i) % $count;
                $candidates[] = [
                    'base_url' => $baseUrl,
                    'api_key' => $primaryKeys[$idx],
                    'model' => $primaryModel,
                    'timeout' => $timeout,
                    'provider' => $driver,
                    'key_index' => $idx + 1,
                    'label' => "{$driver}#key" . ($idx + 1),
                ];
            }
        }

        return $candidates;
    }

    /**
     * 构建备选服务商候选队列。
     *
     * @return array<int, array{base_url: string, api_key: string, model: string, timeout: int, provider: string, key_index: int, label: string}>
     */
    protected function buildFallbackCandidates(bool $vision): array
    {
        $candidates = [];
        $primaryModel = (string) ($vision ? config('ai.vision_model') : config('ai.text_model'));
        $timeout = max(5, (int) config('ai.timeout', 35));
        $fbBaseUrl = rtrim((string) config('ai.fallback.base_url', ''), '/');
        $fbKeys = (array) config('ai.fallback.api_keys', []);
        $fbModel = (string) ($vision ? config('ai.fallback.vision_model') : config('ai.fallback.text_model'));
        if ($fbModel === '') {
            $fbModel = $primaryModel;
        }
        $fbTimeout = max(5, (int) config('ai.fallback.timeout', $timeout));

        if ($fbBaseUrl !== '' && $fbModel !== '') {
            foreach ($fbKeys as $idx => $key) {
                $candidates[] = [
                    'base_url' => $fbBaseUrl,
                    'api_key' => $key,
                    'model' => $fbModel,
                    'timeout' => $fbTimeout,
                    'provider' => 'fallback',
                    'key_index' => $idx + 1,
                    'label' => "fallback#key" . ($idx + 1),
                ];
            }
        }

        return $candidates;
    }

    protected function extractErrorMessage(Response $response): string
    {
        $json = $response->json();
        if (is_array($json)) {
            $msg = data_get($json, 'error.message')
                ?? data_get($json, 'message')
                ?? data_get($json, 'errors.message');
            if (is_string($msg) && $msg !== '') {
                return mb_substr($msg, 0, 200);
            }
        }

        return mb_substr(trim($response->body()) ?: '未知错误', 0, 200);
    }
}
