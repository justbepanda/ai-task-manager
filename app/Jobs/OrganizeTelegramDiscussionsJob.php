<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\TelegramChat;
use App\Telegram\OrganizeTelegramDiscussions;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class OrganizeTelegramDiscussionsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 180;

    public int $uniqueFor = 300;

    public array $backoff = [60, 180];

    public function __construct(public int $chatId) {}

    public function uniqueId(): string
    {
        return 'telegram-discussions:'.$this->chatId;
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->uniqueId()))->dontRelease()->expireAfter(240)];
    }

    public function handle(OrganizeTelegramDiscussions $organizer): void
    {
        $chat = TelegramChat::query()->find($this->chatId);
        if (! $chat?->is_active) {
            return;
        }
        $latest = $organizer->pending($chat)->latest('created_at')->first();
        $readyAt = $latest?->created_at?->copy()->addSeconds((int) config('telegram.discussions.pause_seconds', 45));
        $oldest = $organizer->pending($chat)->oldest('created_at')->first();
        if ($readyAt !== null && $oldest !== null) {
            $deadline = $oldest->created_at->copy()->addSeconds((int) config('telegram.discussions.max_wait_seconds', 180));
            if ($deadline->lessThan($readyAt)) {
                $readyAt = $deadline;
            }
        }
        if ($readyAt !== null && $readyAt->isFuture()) {
            self::dispatch($chat->id)->delay($readyAt);

            return;
        }
        $organizer->handle($chat);
        if ($organizer->pending($chat)->exists()) {
            self::dispatch($chat->id)->delay(now()->addSeconds(10));
        }
    }

    public function failed(?\Throwable $error): void
    {
        $chat = TelegramChat::query()->find($this->chatId);
        if ($chat !== null) {
            app(OrganizeTelegramDiscussions::class)->markReview($chat);
        }
    }
}
