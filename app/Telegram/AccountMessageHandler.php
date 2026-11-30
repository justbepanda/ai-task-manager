<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Jobs\ImportTelegramMessageJob;
use App\Models\TelegramChat;
use danog\MadelineProto\EventHandler\Attributes\Handler;
use danog\MadelineProto\EventHandler\Message;
use danog\MadelineProto\SimpleEventHandler;

final class AccountMessageHandler extends SimpleEventHandler
{
    #[Handler]
    public function receive(Message $message): void
    {
        app(TelegramConnection::class)->load();
        $chat = TelegramChat::query()->where('user_id', config('telegram.owner_user_id'))
            ->where('chat_id', $message->chatId)->where('is_active', true)->first();
        if ($chat === null || trim($message->message) === '') {
            return;
        }

        $info = $this->getInfo($message->senderId);
        $sender = $info['User'] ?? $info['Chat'] ?? [];
        $name = $sender['title'] ?? trim(($sender['first_name'] ?? '').' '.($sender['last_name'] ?? ''));

        ImportTelegramMessageJob::dispatch($chat->id, [
            'id' => $message->id,
            'sender_id' => $message->senderId,
            'sender_name' => $name,
            'text' => $message->message,
            'date' => $message->date,
            'outgoing' => $message->out,
            'reply_to_id' => $message->replyToMsgId,
            'topic_id' => $message->topicId,
        ]);
    }
}
