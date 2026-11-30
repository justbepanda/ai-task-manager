<?php

namespace App\Providers;

use App\AI\Contracts\AiAnalyzer;
use App\AI\DeepSeekAiAnalyzer;
use App\AI\GeminiAiAnalyzer;
use App\Hermes\Contracts\HermesAgent;
use App\Hermes\Contracts\LlmProvider;
use App\Hermes\DefaultHermesAgent;
use App\Mail\Contracts\MailProvider;
use App\Mail\YandexMailProvider;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(GeminiAiAnalyzer::class);
        $this->app->singleton(DeepSeekAiAnalyzer::class);
        $this->app->bind(AiAnalyzer::class, function ($app) {
            return match ((string) config('ai.provider', 'deepseek')) {
                'gemini' => $app->make(GeminiAiAnalyzer::class),
                default => $app->make(DeepSeekAiAnalyzer::class),
            };
        });
        $this->app->bind(LlmProvider::class, fn ($app) => $app->make(AiAnalyzer::class));
        $this->app->bind(HermesAgent::class, DefaultHermesAgent::class);
        $this->app->bind(MailProvider::class, YandexMailProvider::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
