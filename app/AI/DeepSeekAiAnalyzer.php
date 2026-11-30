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

class DeepSeekAiAnalyzer implements AiAnalyzer
{
    /** @var list<int> */
    private const RETRYABLE_STATUSES = [408, 500, 502, 503, 504];

    private ?string $lastModel = null;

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
        $apiKey = trim((string) config('ai.deepseek.api_key', ''));
        if ($apiKey === '') {
            throw new AnalysisException('DeepSeek API key is not configured', 'config_error');
        }

        $timeout = (int) config('ai.deepseek.timeout', 90);
        $baseUrl = rtrim((string) config('ai.deepseek.base_url', 'https://api.deepseek.com'), '/');
        $maxAttempts = max(1, (int) config('ai.deepseek.retry.max_attempts', 3));
        $baseDelayMs = max(0, (int) config('ai.deepseek.retry.base_delay_ms', 800));
        $url = $baseUrl.'/chat/completions';

        $models = $this->modelCandidates();
        $lastStatus = null;
        $lastException = null;
        $this->lastModel = null;

        foreach ($models as $modelIndex => $model) {
            $this->lastModel = $model;
            $hasFallbackModel = $modelIndex < count($models) - 1;

            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                try {
                    $response = Http::timeout($timeout)
                        ->withToken($apiKey)
                        ->acceptJson()
                        ->post($url, $this->requestBody($systemPrompt, $userPrompt, $model));
                } catch (ConnectionException $e) {
                    $lastException = $e;
                    Log::warning('DeepSeek API connection failed', [
                        'model' => $model,
                        'attempt' => $attempt,
                    ]);

                    if ($attempt < $maxAttempts) {
                        $this->sleepBeforeRetry($baseDelayMs, $attempt);

                        continue;
                    }

                    if ($hasFallbackModel) {
                        continue 2;
                    }

                    throw new AnalysisException(
                        'DeepSeek временно недоступен (сеть). Повтор в очереди через минуту.',
                        'http_error',
                        $e,
                    );
                } catch (Throwable $e) {
                    throw new AnalysisException('DeepSeek API request failed', 'http_error', $e);
                }

                if ($response->successful()) {
                    return $this->parseSuccessfulResponse($response);
                }

                $lastStatus = $response->status();
                Log::warning('DeepSeek API HTTP error', [
                    'status' => $lastStatus,
                    'model' => $model,
                    'attempt' => $attempt,
                ]);

                if ($lastStatus === 429) {
                    if ($hasFallbackModel) {
                        Log::info('DeepSeek rate limited; switching to fallback model', [
                            'from' => $model,
                            'to' => $models[$modelIndex + 1],
                        ]);

                        continue 2;
                    }

                    throw new AnalysisException(
                        $this->userFacingHttpError($lastStatus, $models),
                        'rate_limit',
                    );
                }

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

                throw new AnalysisException(
                    $this->userFacingHttpError($lastStatus, $models),
                    $this->errorTypeForHttpStatus($lastStatus),
                );
            }
        }

        throw new AnalysisException(
            $this->userFacingHttpError($lastStatus, $models),
            $this->errorTypeForHttpStatus($lastStatus),
            $lastException,
        );
    }

    /**
     * @return list<string>
     */
    private function modelCandidates(): array
    {
        $primary = (string) config('ai.deepseek.model', 'deepseek-flash');
        $fallbacks = config('ai.deepseek.fallback_models', []);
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
        $thinking = (string) config('ai.deepseek.thinking', 'disabled');
        if (! in_array($thinking, ['enabled', 'disabled'], true)) {
            $thinking = 'disabled';
        }

        return [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => SensitiveDataSanitizer::redactPrompt($systemPrompt)],
                ['role' => 'user', 'content' => SensitiveDataSanitizer::redactPrompt($userPrompt)],
            ],
            'temperature' => 0.2,
            'max_tokens' => max(256, (int) config('ai.deepseek.max_tokens', 4096)),
            'response_format' => ['type' => 'json_object'],
            'thinking' => ['type' => $thinking],
            'stream' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseSuccessfulResponse(Response $response): array
    {
        $text = data_get($response->json(), 'choices.0.message.content');
        if (! is_string($text) || trim($text) === '') {
            throw new AnalysisException(
                'DeepSeek вернул пустой JSON. Анализ будет повторён автоматически.',
                'http_error',
            );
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

    /**
     * @param  list<string>  $models
     */
    private function userFacingHttpError(?int $status, array $models = []): string
    {
        $modelsHint = $models !== []
            ? ' Пробовали: '.implode(', ', $models).'.'
            : '';

        if ($status === 429) {
            return 'DeepSeek перегружен (лимит запросов).'.$modelsHint.' Анализ будет повторён автоматически.';
        }

        if ($status === 401 || $status === 403) {
            return 'DeepSeek отклонил ключ (HTTP '.$status.'). Проверьте DEEPSEEK_API_KEY.';
        }

        if ($status === 404) {
            return 'DeepSeek: модель недоступна (HTTP 404). Проверьте DEEPSEEK_MODEL / DEEPSEEK_FALLBACK_MODELS.';
        }

        if ($status !== null && $status >= 500) {
            return 'DeepSeek временно недоступен (HTTP '.$status.'). Анализ будет повторён автоматически.';
        }

        if ($status !== null) {
            return 'DeepSeek API returned HTTP '.$status;
        }

        return 'DeepSeek API request failed';
    }

    private function errorTypeForHttpStatus(?int $status): string
    {
        if ($status === 429) {
            return 'rate_limit';
        }

        if ($status === 401 || $status === 403 || $status === 404) {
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
            throw new AnalysisException('DeepSeek returned invalid JSON', 'parse_error', $e);
        }

        if (! is_array($decoded)) {
            throw new AnalysisException('DeepSeek JSON root must be an object', 'parse_error');
        }

        return $decoded;
    }
}
