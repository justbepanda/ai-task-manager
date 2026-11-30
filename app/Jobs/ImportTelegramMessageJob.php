<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\TelegramChat;
use App\Telegram\ImportTelegramMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ImportTelegramMessageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $chatId, public array $payload) {}

    public function handle(ImportTelegramMessage $import): void
    {
        $chat = TelegramChat::query()->find($this->chatId);
        if ($chat?->is_active) {
            $import->handle($chat, $this->payload);
        }
    }
}
