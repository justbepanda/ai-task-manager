<?php

namespace App\AI;

use App\AI\Contracts\AiAnalyzer;
use App\AI\DTO\MessageContext;
use App\AI\Exceptions\AnalysisException;
use App\AI\Prompts\MessageAnalysisPrompt;
use App\Support\SensitiveDataSanitizer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class GeminiAiAnalyzer implements AiAnalyzer
{
    /** @var list<int> */
    private const RETRYABLE_STATUSES = [408, 500, 502, 503, 504];

    private ?string $lastModel = null;

    /**
     * Model that produced the last successful response (or last attempted on failure).
     */
    public function lastModel(): ?string
    {
        return $this->lastModel;
    }

    /**
     * @return array<string, mixed>
     */
    public function analyze(MessageContext $context): array
    {
        return $this->completeJson(
            MessageAnalysisPrompt::system($context),
            MessageAnalysisPrompt::user($context),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function completeJson(string $systemPrompt, string $userPrompt): array
    {
        $timeout = (int) config('ai.gemini.timeout', 60);
        $baseUrl = rtrim((string) config('ai.gemini.base_url'), '/');
        $maxAttempts = max(1, (int) config('ai.gemini.retry.max_attempts', 3));
        $baseDelayMs = max(0, (int) config('ai.gemini.retry.base_delay_ms', 800));

        $apiKeys = $this->apiKeyCandidates();
        if ($apiKeys === []) {
            throw new AnalysisException('Gemini API key is not configured', 'config_error');
        }

        $models = $this->modelCandidates();
        $lastStatus = null;
        $lastException = null;
        $this->lastModel = null;
        $keysTried = 0;

        foreach ($apiKeys as $keyIndex => $apiKey) {
            $keysTried++;
            $hasNextKey = $keyIndex < count($apiKeys) - 1;

            foreach ($models as $modelIndex => $model) {
                $this->lastModel = $model;
                $url = "{$baseUrl}/models/{$model}:generateContent";
                $hasFallbackModel = $modelIndex < count($models) - 1;

                for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                    try {
                        $response = Http::timeout($timeout)
                            ->withHeaders([
                                'x-goog-api-key' => $apiKey,
                                'Content-Type' => 'application/json',
                            ])
                            ->post($url, $this->requestBody($systemPrompt, $userPrompt, $model));
                    } catch (ConnectionException $e) {
                        $lastException = $e;
                        Log::warning('Gemini API connection failed', [
                            'model' => $model,
                            'api_key_index' => $keyIndex + 1,
                            'attempt' => $attempt,
                        ]);

                        if ($attempt < $maxAttempts) {
                            $this->sleepBeforeRetry($baseDelayMs, $attempt);

                            continue;
                        }

                        if ($hasFallbackModel) {
                            continue 2;
                        }

                        if ($hasNextKey) {
                            Log::info('Gemini network error; switching API key', [
                                'from_key_index' => $keyIndex + 1,
                                'to_key_index' => $keyIndex + 2,
                            ]);

                            continue 3;
                        }

                        throw new AnalysisException(
                            'Gemini временно недоступен (сеть). Повтор в очереди через минуту.',
                            'http_error',
                            $e,
                        );
                    } catch (Throwable $e) {
                        throw new AnalysisException('Gemini API request failed', 'http_error', $e);
                    }

                    if ($response->successful()) {
                        return $this->parseSuccessfulResponse($response);
                    }

                    $lastStatus = $response->status();
                    Log::warning('Gemini API HTTP error', [
                        'status' => $lastStatus,
                        'model' => $model,
                        'api_key_index' => $keyIndex + 1,
                        'attempt' => $attempt,
                    ]);

                    // Rate limit: prefer next account key (quota is usually per key).
                    if ($lastStatus === 429) {
                        if ($hasNextKey) {
                            Log::info('Gemini rate limited; switching API key', [
                                'from_key_index' => $keyIndex + 1,
                                'to_key_index' => $keyIndex + 2,
                                'model' => $model,
                            ]);

                            continue 3;
                        }

                        if ($hasFallbackModel) {
                            Log::info('Gemini rate limited; switching to fallback model (last API key)', [
                                'from' => $model,
                                'to' => $models[$modelIndex + 1],
                                'api_key_index' => $keyIndex + 1,
                            ]);

                            continue 2;
                        }

                        throw new AnalysisException(
                            $this->userFacingHttpError($lastStatus, $models, $keysTried),
                            'rate_limit',
                        );
                    }

                    // Unknown/retired model id — try next candidate on same key.
                    if ($lastStatus === 404 && $hasFallbackModel) {
                        continue 2;
                    }

                    $retryable = in_array($lastStatus, self::RETRYABLE_STATUSES, true);
                    if ($retryable && $attempt < $maxAttempts) {
                        $this->sleepBeforeRetry($baseDelayMs, $attempt);

                        continue;
                    }

                    if ($retryable && $hasFallbackModel) {
                        continue 2;
                    }

                    if ($retryable && $hasNextKey) {
                        Log::info('Gemini transient error; switching API key', [
                            'status' => $lastStatus,
                            'from_key_index' => $keyIndex + 1,
                            'to_key_index' => $keyIndex + 2,
                        ]);

                        continue 3;
                    }

                    throw new AnalysisException(
                        $this->userFacingHttpError($lastStatus, $models, $keysTried),
                        $this->errorTypeForHttpStatus($lastStatus),
                    );
                }
            }
        }

        throw new AnalysisException(
            $this->userFacingHttpError($lastStatus, $models, $keysTried),
            $this->errorTypeForHttpStatus($lastStatus),
            $lastException,
        );
    }

    /**
     * @return list<string>
     */
    private function apiKeyCandidates(): array
    {
        $keys = config('ai.gemini.api_keys', []);
        if (! is_array($keys)) {
            $keys = [];
        }

        $primary = config('ai.gemini.api_key');
        if (is_string($primary) && trim($primary) !== '') {
            array_unshift($keys, trim($primary));
        }

        $out = [];
        foreach ($keys as $key) {
            if (! is_string($key)) {
                continue;
            }
            $key = trim($key);
            if ($key === '' || in_array($key, $out, true)) {
                continue;
            }
            $out[] = $key;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function modelCandidates(): array
    {
        $primary = (string) config('ai.gemini.model', 'gemini-3.6-flash');
        $fallbacks = config('ai.gemini.fallback_models', []);
        if (! is_array($fallbacks)) {
            $fallbacks = [];
        }

        $models = [$primary];
        foreach ($fallbacks as $fallback) {
            if (! is_string($fallback) || $fallback === '' || in_array($fallback, $models, true)) {
                continue;
            }
            $models[] = $fallback;
        }

        return $models;
    }

    /**
     * @return array<string, mixed>
     */
    private function requestBody(string $systemPrompt, string $userPrompt, string $model): array
    {
        $generationConfig = [
            'temperature' => 0.2,
            'responseMimeType' => 'application/json',
        ];

        $thinkingLevel = config('ai.gemini.thinking_level');
        if (
            is_string($thinkingLevel)
            && $thinkingLevel !== ''
            && str_starts_with($model, 'gemini-3')
        ) {
            $generationConfig['thinkingConfig'] = [
                'thinkingLevel' => $thinkingLevel,
            ];
        }

        return [
            'system_instruction' => [
                'parts' => [
                    ['text' => SensitiveDataSanitizer::redactPrompt($systemPrompt)],
                ],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => SensitiveDataSanitizer::redactPrompt($userPrompt)],
                    ],
                ],
            ],
            'generationConfig' => $generationConfig,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseSuccessfulResponse(Response $response): array
    {
        $text = data_get($response->json(), 'candidates.0.content.parts.0.text');
        if (! is_string($text) || trim($text) === '') {
            throw new AnalysisException('Gemini API returned empty content', 'parse_error');
        }

        return $this->parseJsonPayload($text);
    }

    private function sleepBeforeRetry(int $baseDelayMs, int $attempt): void
    {
        if ($baseDelayMs <= 0) {
            return;
        }

        $delayMs = (int) ($baseDelayMs * (2 ** ($attempt - 1)));
        $jitterMs = random_int(0, (int) max(1, $baseDelayMs / 2));
        usleep(($delayMs + $jitterMs) * 1000);
    }

    private function userFacingHttpError(?int $status, array $models = [], int $keysTried = 1): string
    {
        $modelsHint = $models !== []
            ? ' Пробовали: '.implode(', ', $models).'.'
            : '';
        $keysHint = $keysTried > 1
            ? ' Ключей: '.$keysTried.'.'
            : '';

        if ($status === 429) {
            return 'Gemini перегружен (лимит запросов).'.$modelsHint.$keysHint.' Анализ будет повторён автоматически.';
        }

        if ($status === 404) {
            return 'Gemini: модель недоступна (HTTP 404). Проверьте GEMINI_MODEL / GEMINI_FALLBACK_MODELS.';
        }

        if ($status !== null && $status >= 500) {
            return 'Gemini временно недоступен (HTTP '.$status.').'.$keysHint.' Анализ будет повторён автоматически.';
        }

        if ($status !== null) {
            return 'Gemini API returned HTTP '.$status;
        }

        return 'Gemini API request failed';
    }

    private function errorTypeForHttpStatus(?int $status): string
    {
        if ($status === 429) {
            return 'rate_limit';
        }

        if ($status === 404) {
            return 'config_error';
        }

        if ($status === null || $status === 408 || $status >= 500) {
            return 'http_error';
        }

        return 'provider_error';
    }

    /**
     * @return array<string, mixed>
     */
    private function parseJsonPayload(string $text): array
    {
        $trimmed = trim($text);

        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $trimmed, $matches) === 1) {
            $trimmed = trim($matches[1]);
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            throw new AnalysisException('Gemini returned invalid JSON', 'parse_error', $e);
        }

        if (! is_array($decoded)) {
            throw new AnalysisException('Gemini JSON root must be an object', 'parse_error');
        }

        return $decoded;
    }
}
