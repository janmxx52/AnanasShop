<?php

namespace App\Services;

use App\Services\Chatbot\GeminiProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;

class GeminiService
{
    /**
     * Text-only compatibility entry point for existing callers.
     */
    public function generate(string $prompt): string
    {
        $content = $this->generateContent(
            [],
            [['role' => 'user', 'parts' => [['text' => $prompt]]]],
        );

        $text = collect($content['parts'])->pluck('text')->filter(fn ($part) => is_string($part))->implode('');
        if (trim($text) === '') {
            throw new GeminiProviderException('invalid_response', 'Gemini returned an empty response.', 502);
        }

        return trim($text);
    }

    /** @return array{role: string, parts: array} Gemini candidate content, preserved for tool-call signatures. */
    public function generateContent(array $systemInstruction, array $contents, array $functionDeclarations = [], ?string $correlationId = null): array
    {
        $correlationId ??= (string) Str::uuid();
        [$apiKey, $baseUrl, $model] = $this->configuration($correlationId);
        $timeout = max(5, min(30, (int) config('services.gemini.timeout', 20)));
        $payload = [
            'contents' => $contents,
            'generationConfig' => ['maxOutputTokens' => 700],
        ];
        if ($systemInstruction !== []) {
            $payload['systemInstruction'] = $systemInstruction;
        }
        if ($functionDeclarations !== []) {
            $payload['tools'] = [['functionDeclarations' => $functionDeclarations]];
            $payload['toolConfig'] = ['functionCallingConfig' => ['mode' => 'AUTO']];
        }

        $startedAt = hrtime(true);
        Log::info('Gemini request started.', [
            'correlation_id' => $correlationId,
            'stage' => 'provider_request',
            'model' => $model,
            'endpoint_host' => parse_url($baseUrl, PHP_URL_HOST),
            'content_count' => count($contents),
            'function_count' => count($functionDeclarations),
            'timeout_seconds' => $timeout,
        ]);

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->connectTimeout(min(10, $timeout))
                ->timeout($timeout)
                ->post("{$baseUrl}/models/{$model}:generateContent", $payload);
        } catch (ConnectionException $exception) {
            $timedOut = str_contains(strtolower($exception->getMessage()), 'timed out')
                || str_contains(strtolower($exception->getMessage()), 'timeout');
            $category = $timedOut ? 'timeout' : 'connection';
            Log::warning($timedOut ? 'Gemini provider timed out.' : 'Gemini provider connection failed.', [
                'correlation_id' => $correlationId,
                'stage' => 'provider_transport',
                'category' => $category,
                'exception' => $exception::class,
            ]);
            throw new GeminiProviderException(
                $category,
                $timedOut ? 'Gemini provider timed out.' : 'Gemini provider connection failed.',
                $timedOut ? 504 : 503,
                ['retryable' => $timedOut],
                $exception,
            );
        } catch (\Throwable $exception) {
            if ($exception instanceof GeminiProviderException) {
                throw $exception;
            }
            Log::warning('Gemini provider request failed.', [
                'correlation_id' => $correlationId,
                'stage' => 'provider_transport',
                'exception' => $exception::class,
            ]);
            throw new GeminiProviderException('provider_error', 'Gemini provider request failed.', 503, [], $exception);
        }

        if (! $response->successful()) {
            $errorPayload = $this->decodeErrorBody($response->body());
            $providerError = is_array($errorPayload['error'] ?? null) ? $errorPayload['error'] : [];
            $errorStatus = strtoupper((string) ($providerError['status'] ?? ''));
            $errorMessage = (string) ($providerError['message'] ?? '');
            $category = $this->classifyError($response->status(), $errorStatus, $errorMessage);
            $retryAfter = $this->safeRetryAfter($response->header('Retry-After'));
            $safeBody = $this->filteredErrorBody($errorPayload, $apiKey, $response->body());
            $elapsedMs = (int) ((hrtime(true) - $startedAt) / 1_000_000);
            Log::log(in_array($response->status(), [400, 401, 403], true) ? 'error' : 'warning', 'Gemini provider returned an error.', [
                'correlation_id' => $correlationId,
                'stage' => 'provider_response',
                'category' => $category,
                'status_code' => $response->status(),
                'provider_status' => $errorStatus ?: null,
                'provider_error_body' => $safeBody,
                'retry_after' => $retryAfter,
                'elapsed_ms' => $elapsedMs,
                'retry_attempts' => 0,
            ]);

            $safeMessage = match ($category) {
                'invalid_credentials' => 'Gemini API credentials were rejected.',
                'quota' => 'Gemini provider quota is exhausted or limited.',
                'rate_limited' => 'Gemini provider rate limit exceeded.',
                'invalid_request' => 'Gemini rejected the generated request.',
                default => 'Gemini provider request failed.',
            };
            $httpStatus = match ($category) {
                'invalid_request' => 502,
                default => 503,
            };
            throw new GeminiProviderException($category, $safeMessage, $httpStatus, [
                'provider_status' => $response->status(),
                'retry_after' => $retryAfter,
                'retry_attempts' => 0,
            ]);
        }

        $content = $response->json('candidates.0.content');
        if (! is_array($content) || ! is_array($content['parts'] ?? null) || $content['parts'] === []) {
            Log::warning('Gemini provider returned an invalid response.', [
                'correlation_id' => $correlationId,
                'stage' => 'provider_response_validation',
                'status_code' => $response->status(),
            ]);
            throw new GeminiProviderException('invalid_response', 'Gemini provider response was invalid.', 502);
        }

        foreach ($content['parts'] as $part) {
            if (! is_array($part) || (! is_string($part['text'] ?? null) && ! is_array($part['functionCall'] ?? null))) {
                Log::warning('Gemini provider returned an invalid response part.', [
                    'correlation_id' => $correlationId,
                    'stage' => 'provider_response_validation',
                    'status_code' => $response->status(),
                ]);
                throw new GeminiProviderException('invalid_response', 'Gemini provider response was invalid.', 502);
            }
        }

        $functionCallCount = count(array_filter($content['parts'], fn ($part) => isset($part['functionCall'])));
        Log::info('Gemini response received.', [
            'correlation_id' => $correlationId,
            'stage' => 'provider_response',
            'status_code' => $response->status(),
            'elapsed_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
            'part_count' => count($content['parts']),
            'function_call_count' => $functionCallCount,
            'finish_reason' => $response->json('candidates.0.finishReason'),
        ]);

        return $content;
    }

    private function configuration(string $correlationId): array
    {
        $apiKey = config('services.gemini.key');
        $model = config('services.gemini.model');
        $baseUrl = rtrim((string) config('services.gemini.base_url'), '/');

        if (! is_string($apiKey) || trim($apiKey) === '') {
            Log::error('Gemini configuration is missing the API key.', [
                'correlation_id' => $correlationId,
                'stage' => 'configuration',
                'config_cached' => app()->configurationIsCached(),
                'key_present' => false,
                'model' => is_string($model) ? $model : null,
                'endpoint_host' => parse_url((string) $baseUrl, PHP_URL_HOST) ?: null,
            ]);
            throw new GeminiProviderException('configuration', 'Gemini API key is missing.', 503, [
                'config_cached' => app()->configurationIsCached(),
                'key_present' => false,
            ]);
        }
        if (! filter_var($baseUrl, FILTER_VALIDATE_URL)
            || parse_url($baseUrl, PHP_URL_SCHEME) !== 'https'
            || ! is_string($model)
            || ! preg_match('/^[A-Za-z0-9._-]{1,100}$/', $model)) {
            Log::error('Gemini configuration is invalid.', [
                'correlation_id' => $correlationId,
                'stage' => 'configuration',
                'config_cached' => app()->configurationIsCached(),
                'model' => is_string($model) ? $model : null,
                'endpoint_host' => parse_url($baseUrl, PHP_URL_HOST) ?: null,
            ]);
            throw new GeminiProviderException('configuration', 'Gemini API configuration is invalid.', 503, [
                'config_cached' => app()->configurationIsCached(),
            ]);
        }

        return [trim($apiKey), $baseUrl, $model];
    }

    private function classifyError(int $httpStatus, string $providerStatus, string $providerMessage): string
    {
        $message = strtolower($providerMessage);
        if (in_array($httpStatus, [401, 403], true)
            || in_array($providerStatus, ['UNAUTHENTICATED', 'PERMISSION_DENIED'], true)
            || str_contains($message, 'api key not valid')
            || str_contains($message, 'invalid api key')) {
            return 'invalid_credentials';
        }
        if ($httpStatus === 429) {
            return str_contains($message, 'quota') || str_contains(strtolower($providerStatus), 'quota')
                || str_contains(strtolower($providerStatus), 'resource_exhausted')
                ? 'quota'
                : 'rate_limited';
        }
        if ($httpStatus === 400) {
            return 'invalid_request';
        }

        return 'provider_error';
    }

    private function decodeErrorBody(string $body): array
    {
        try {
            $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);

            return is_array($payload) ? $payload : [];
        } catch (JsonException) {
            return [];
        }
    }

    private function safeRetryAfter(?string $retryAfter): ?string
    {
        return is_string($retryAfter) && preg_match('/^\d{1,6}$/', trim($retryAfter))
            ? trim($retryAfter)
            : null;
    }

    private function filteredErrorBody(array $payload, string $apiKey, string $rawBody): string
    {
        $safe = $this->redact($payload['error'] ?? $rawBody, $apiKey);
        try {
            $encoded = json_encode($safe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $encoded = '[unavailable]';
        }

        return mb_substr($encoded, 0, 2000);
    }

    private function redact(mixed $value, string $apiKey): mixed
    {
        if (is_array($value)) {
            $safe = [];
            foreach ($value as $key => $item) {
                if (is_string($key) && preg_match('/api[_ -]?key|authorization|bearer|token|secret|password/i', $key)) {
                    $safe[$key] = '[REDACTED]';
                } else {
                    $safe[$key] = $this->redact($item, $apiKey);
                }
            }

            return $safe;
        }
        if (! is_string($value)) {
            return $value;
        }

        $value = str_replace($apiKey, '[REDACTED]', $value);
        $value = preg_replace('/\bAIza[0-9A-Za-z_-]{20,}\b/', '[REDACTED_KEY]', $value) ?? $value;
        $value = preg_replace('/\bAQ\.[A-Za-z0-9_-]{20,}\b/', '[REDACTED_KEY]', $value) ?? $value;
        $value = preg_replace('/(?i)(api[_ -]?key|authorization|bearer|token|secret|password)(["\'\s:=]+)[^,"\'\s}]+/', '$1$2[REDACTED]', $value) ?? $value;

        return mb_substr($value, 0, 1000);
    }
}
