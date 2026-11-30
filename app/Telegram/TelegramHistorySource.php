<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Models\TelegramChat;
use danog\MadelineProto\API;
use RuntimeException;

class TelegramHistorySource
{
    public function recent(TelegramChat $chat, int $limit): array
    {
        $client = app(TelegramAccount::class)->client();
        if ($client->getAuthorization() !== API::LOGGED_IN) {
            throw new RuntimeException('Сначала завершите вход в Telegram.');
        }

        return $client->messages->getHistory(peer: $chat->chat_id, limit: $limit);
    }
}
