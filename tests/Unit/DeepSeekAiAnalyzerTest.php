<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\AI\DeepSeekAiAnalyzer;
use App\AI\Exceptions\AnalysisException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DeepSeekAiAnalyzerTest extends TestCase
{
    public function test_parses_json_object_from_chat_completion(): void
    {
        config([
            'ai.deepseek.api_key' => 'test-key',
            'ai.deepseek.model' => 'deepseek-flash',
            'ai.deepseek.fallback_models' => [],
            'ai.deepseek.base_url' => 'https://api.deepseek.com',
            'ai.deepseek.timeout' => 5,
            'ai.deepseek.max_tokens' => 512,
            'ai.deepseek.thinking' => 'disabled',
            'ai.deepseek.retry.max_attempts' => 1,
            'ai.deepseek.retry.base_delay_ms' => 0,
        ]);

        Http::fake([
            'https://api.deepseek.com/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => '{"ok":true,"n":1}']],
                ],
            ], 200),
        ]);

        $analyzer = new DeepSeekAiAnalyzer;
        $result = $analyzer->completeJson('верни json', 'user');

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['n']);
        $this->assertSame('deepseek-flash', $analyzer->lastModel());

        Http::assertSent(function ($request): bool {
            $body = $request->data();

            return $request->hasHeader('Authorization', 'Bearer test-key')
                && ($body['model'] ?? null) === 'deepseek-flash'
                && ($body['response_format']['type'] ?? null) === 'json_object'
                && ($body['thinking']['type'] ?? null) === 'disabled'
                && ($body['stream'] ?? null) === false;
        });
    }

    public function test_retries_503_then_succeeds(): void
    {
        config([
            'ai.deepseek.api_key' => 'test-key',
            'ai.deepseek.model' => 'deepseek-flash',
            'ai.deepseek.fallback_models' => [],
            'ai.deepseek.retry.max_attempts' => 3,
            'ai.deepseek.retry.base_delay_ms' => 0,
        ]);

        Http::fake([
            'https://api.deepseek.com/chat/completions' => Http::sequence()
                ->push(['error' => ['message' => 'unavailable']], 503)
                ->push(['error' => ['message' => 'unavailable']], 503)
                ->push([
                    'choices' => [
                        ['message' => ['content' => '{"groups":[]}']],
                    ],
                ], 200),
        ]);

        $result = (new DeepSeekAiAnalyzer)->completeJson('json', 'user');

        $this->assertSame([], $result['groups']);
        Http::assertSentCount(3);
    }

    public function test_rate_limit_is_retryable(): void
    {
        config([
            'ai.deepseek.api_key' => 'test-key',
            'ai.deepseek.model' => 'deepseek-flash',
            'ai.deepseek.fallback_models' => [],
            'ai.deepseek.retry.max_attempts' => 1,
            'ai.deepseek.retry.base_delay_ms' => 0,
        ]);

        Http::fake([
            'https://api.deepseek.com/chat/completions' => Http::response(['error' => 'rate'], 429),
        ]);

        try {
            (new DeepSeekAiAnalyzer)->completeJson('json', 'user');
            $this->fail('expected AnalysisException');
        } catch (AnalysisException $e) {
            $this->assertSame('rate_limit', $e->errorType);
            $this->assertTrue($e->isRetryable());
        }
    }

    public function test_empty_json_content_is_retryable(): void
    {
        config([
            'ai.deepseek.api_key' => 'test-key',
            'ai.deepseek.model' => 'deepseek-flash',
            'ai.deepseek.fallback_models' => [],
            'ai.deepseek.retry.max_attempts' => 1,
        ]);

        Http::fake([
            'https://api.deepseek.com/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => '   ']],
                ],
            ], 200),
        ]);

        try {
            (new DeepSeekAiAnalyzer)->completeJson('json', 'user');
            $this->fail('expected AnalysisException');
        } catch (AnalysisException $e) {
            $this->assertSame('http_error', $e->errorType);
            $this->assertTrue($e->isRetryable());
        }
    }

    public function test_missing_key_is_config_error(): void
    {
        config([
            'ai.deepseek.api_key' => '',
        ]);

        try {
            (new DeepSeekAiAnalyzer)->completeJson('json', 'user');
            $this->fail('expected AnalysisException');
        } catch (AnalysisException $e) {
            $this->assertSame('config_error', $e->errorType);
            $this->assertFalse($e->isRetryable());
        }
    }
}
