<?php

namespace Tests\Unit;

use App\AI\DeepSeekAiAnalyzer;
use App\AI\GeminiAiAnalyzer;
use App\Support\SensitiveDataSanitizer;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LlmCredentialRedactionTest extends TestCase
{
    public static function providers(): array
    {
        return [['deepseek'], ['gemini']];
    }

    #[DataProvider('providers')]
    public function test_credentials_are_removed_from_actual_http_payload(string $provider): void
    {
        config(["ai.$provider.api_key" => 'test-api-key', "ai.$provider.api_keys" => [],
            "ai.$provider.base_url" => "https://$provider.example.test", "ai.$provider.model" => $provider === 'gemini' ? 'gemini-2.0-flash' : 'deepseek-flash',
            "ai.$provider.fallback_models" => [], "ai.$provider.retry.max_attempts" => 1]);
        Http::fake(['*' => Http::response([
            'choices' => [['message' => ['content' => '{"ok":true}']]],
            'candidates' => [['content' => ['parts' => [['text' => '{"ok":true}']]]]],
        ])]);
        $prompt = json_encode(['message' => ['body' => "Нужно обновить настройки.\nПароль: SENTINEL_PASSWORD\nСтатус: в работе\nДоступы SENTINEL_LOGIN / SENTINEL_PAIR)", 'quoted_excerpt' => 'password="SENTINEL_QUOTED"'],
            'project' => ['password' => 'SENTINEL_FIELD', 'instructions' => 'https://service.example.test/?token=SENTINEL_TOKEN&task=123']], JSON_UNESCAPED_UNICODE);
        $analyzer = $provider === 'deepseek' ? new DeepSeekAiAnalyzer : new GeminiAiAnalyzer;
        $this->assertTrue($analyzer->completeJson('Return JSON', $prompt)['ok']);
        Http::assertSent(function ($request): bool {
            $data = $request->data();
            $content = $data['messages'][1]['content'] ?? $data['contents'][0]['parts'][0]['text'];
            $decoded = json_decode($content, true);

            return ! str_contains($content, 'SENTINEL_') && str_contains($content, '[redacted]')
                && str_contains($decoded['message']['body'], 'Статус: в работе')
                && str_contains($decoded['project']['instructions'], 'task=123');
        });
    }

    public function test_plain_text_and_html_credentials_are_redacted_without_losing_work_context(): void
    {
        $value = SensitiveDataSanitizer::redactPrompt('Пароль:</b> SECRET_VALUE <br>Нужно проверить интеграцию.');
        $this->assertStringNotContainsString('SECRET_VALUE', $value);
        $this->assertStringContainsString('Нужно проверить интеграцию', $value);
    }
}
