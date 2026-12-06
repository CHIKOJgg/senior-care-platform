<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;

/**
 * Small OpenAI-compatible client used for the anti-fraud check.
 *
 * OpenRouter is the default gateway. The client intentionally has no Composer
 * dependency: it uses ext-curl when available and falls back to PHP streams.
 */
final class AiClient
{
    private const DEFAULT_BASE_URL = 'https://openrouter.ai/api/v1';
    private const DEFAULT_MODEL = 'openrouter/free';
    private const DEFAULT_TIMEOUT = 20;

    /** Providers that speak the OpenAI chat-completions protocol. */
    private const SUPPORTED_PROVIDERS = ['openrouter', 'openai-compatible', 'openai'];

    public static function provider(): string
    {
        return strtolower(trim((string)(getenv('AI_PROVIDER') ?: 'heuristic')));
    }

    public static function model(): string
    {
        $model = trim((string)(getenv('AI_MODEL') ?: ''));
        if ($model === '') {
            return self::DEFAULT_MODEL;
        }

        // This project is configured for free OpenRouter models only.
        // Accept the free router or a concrete model id ending in ":free".
        if ($model !== self::DEFAULT_MODEL && !str_ends_with($model, ':free')) {
            Logger::warning('Non-free AI model configured; using openrouter/free instead', [
                'model' => $model,
            ]);
            return self::DEFAULT_MODEL;
        }

        return $model;
    }

    public static function baseUrl(): string
    {
        $url = trim((string)(getenv('AI_BASE_URL') ?: ''));
        return rtrim($url !== '' ? $url : self::DEFAULT_BASE_URL, '/');
    }

    public static function isConfigured(): bool
    {
        $key = trim((string)(getenv('AI_API_KEY') ?: ''));
        return $key !== '' && in_array(self::provider(), self::SUPPORTED_PROVIDERS, true);
    }

    /**
     * External calls are disabled in the deterministic test environment unless
     * AI_ENABLE_IN_TESTS=true is set explicitly.
     */
    public static function isEnabled(): bool
    {
        if ((getenv('APP_ENV') ?: 'local') === 'testing' && getenv('AI_ENABLE_IN_TESTS') !== 'true') {
            return false;
        }
        return self::isConfigured();
    }

    /**
     * Send a chat-completion request and return the assistant text.
     *
     * @param array{model?: string, temperature?: float, max_tokens?: int, json?: bool} $options
     */
    public static function chat(string $systemPrompt, string $userPrompt, array $options = []): ?string
    {
        if (!self::isEnabled()) {
            return null;
        }

        $payload = [
            'model' => (string)($options['model'] ?? self::model()),
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            'temperature' => (float)($options['temperature'] ?? 0.1),
            'max_tokens' => (int)($options['max_tokens'] ?? 450),
        ];

        if (($options['json'] ?? true) === true) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $raw = self::send($payload, true);
        if ($raw === null) {
            return null;
        }

        return self::extractContent($raw);
    }

    /**
     * Extract a JSON object from a model answer. Handles markdown fences and
     * short explanatory text around the object.
     *
     * @return array<string, mixed>|null
     */
    public static function extractJson(string $content): ?array
    {
        $trimmed = trim($content);
        if ($trimmed === '') {
            return null;
        }

        $trimmed = preg_replace('/^```(?:json)?\s*/i', '', $trimmed) ?? $trimmed;
        $trimmed = preg_replace('/\s*```$/', '', $trimmed) ?? $trimmed;

        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $start = strpos($trimmed, '{');
        $end = strrpos($trimmed, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $decoded = json_decode(substr($trimmed, $start, $end - $start + 1), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function send(array $payload, bool $retryWithoutJson): ?string
    {
        $url = self::baseUrl() . '/chat/completions';
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            return null;
        }

        $key = trim((string)(getenv('AI_API_KEY') ?: ''));
        $timeout = (int)(getenv('AI_TIMEOUT_SECONDS') ?: self::DEFAULT_TIMEOUT);
        $timeout = max(2, min(30, $timeout));

        $headers = [
            'Authorization: Bearer ' . $key,
            'Content-Type: application/json',
            'Accept: application/json',
        ];

        $siteUrl = trim((string)(getenv('APP_URL') ?: ''));
        $appName = trim((string)(getenv('APP_NAME') ?: 'ZabotaRyadom'));
        if ($siteUrl !== '') {
            $headers[] = 'HTTP-Referer: ' . $siteUrl;
        }
        $headers[] = 'X-OpenRouter-Title: ' . $appName;

        [$status, $raw, $error] = self::httpPost($url, $body, $headers, $timeout);

        // Some models do not support response_format=json_object. Retry once
        // without it and rely on prompt instructions plus extractJson().
        if ($status === 400 && $retryWithoutJson && isset($payload['response_format'])) {
            unset($payload['response_format']);
            return self::send($payload, false);
        }

        if ($status < 200 || $status >= 300 || $raw === null || $raw === '') {
            Logger::warning('AI provider request failed', [
                'provider' => self::provider(),
                'model' => self::model(),
                'status' => $status,
                'curl_error' => $error,
                'response' => mb_substr((string)$raw, 0, 300),
            ]);
            return null;
        }

        return $raw;
    }

    /**
     * @param array<int, string> $headers
     * @return array{0: int, 1: string|null, 2: string}
     */
    private static function httpPost(string $url, string $body, array $headers, int $timeout): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                return [0, null, 'curl_init failed'];
            }

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);

            $raw = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            return [$status, is_string($raw) ? $raw : null, $error];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers),
                'content' => $body,
                'timeout' => $timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $raw = @file_get_contents($url, false, $context);
        $status = 0;
        if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0], $matches)) {
            $status = (int)$matches[1];
        }

        if ($raw === false) {
            $lastError = error_get_last();
            return [$status, null, (string)($lastError['message'] ?? 'stream request failed')];
        }

        return [$status, $raw, ''];
    }

    private static function extractContent(string $raw): ?string
    {
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            Logger::warning('AI provider returned invalid JSON');
            return null;
        }

        if (isset($data['error'])) {
            $message = is_array($data['error'])
                ? (string)($data['error']['message'] ?? 'unknown error')
                : (string)$data['error'];
            Logger::warning('AI provider returned an error', [
                'provider' => self::provider(),
                'model' => self::model(),
                'message' => mb_substr($message, 0, 300),
            ]);
            return null;
        }

        $choice = $data['choices'][0] ?? null;
        $content = is_array($choice) ? ($choice['message']['content'] ?? null) : null;

        if (is_string($content)) {
            if (trim($content) === '') {
                self::logEmptyContent($choice);
                return null;
            }
            return $content;
        }

        if (is_array($content)) {
            $parts = [];
            foreach ($content as $part) {
                if (is_string($part)) {
                    $parts[] = $part;
                } elseif (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                    $parts[] = $part['text'];
                }
            }
            $joined = trim(implode("\n", $parts));
            if ($joined !== '') {
                return $joined;
            }
        }

        self::logEmptyContent($choice);
        return null;
    }

    private static function logEmptyContent(mixed $choice): void
    {
        Logger::warning('AI provider returned an empty response', [
            'provider' => self::provider(),
            'model' => self::model(),
            'finish_reason' => is_array($choice) ? (string)($choice['finish_reason'] ?? '') : '',
        ]);
    }
}
