<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Enums\MailSource;
use App\Jobs\OrganizeTelegramDiscussionsJob;
use App\Mail\DTO\NormalizedIncomingMessage;
use App\Mail\Services\PersistIncomingMessage;
use App\Models\Message;
use App\Models\TelegramChat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ImportTelegramMessage
{
    public function __construct(private readonly PersistIncomingMessage $persist) {}

    public function handle(TelegramChat $chat, array $payload): ?Message
    {
        if (! $chat->is_active || trim((string) ($payload['text'] ?? '')) === '') {
            return null;
        }
        $prefix = 'telegram:'.$chat->user_id.':'.$chat->chat_id.':';
        $externalId = $prefix.$payload['id'];
        $existing = Message::query()->where('source', MailSource::Telegram)->where('external_id', $externalId)->first();
        if ($existing !== null) {
            if (($existing->metadata['discussion_status'] ?? null) === 'pending') {
                OrganizeTelegramDiscussionsJob::dispatch($chat->id)->delay(now()->addSeconds((int) config('telegram.discussions.pause_seconds', 45)))->afterCommit();
            }

            return $existing;
        }
        $replyId = ! empty($payload['reply_to_id']) ? $prefix.$payload['reply_to_id'] : null;
        $thread = ! empty($payload['topic_id']) ? $prefix.'topic:'.$payload['topic_id'] : null;

        return DB::transaction(function () use ($chat, $payload, $externalId, $replyId, $thread): Message {
            $result = $this->persist->handle(new NormalizedIncomingMessage(
                source: MailSource::Telegram,
                externalId: $externalId,
                sender: trim((string) ($payload['sender_name'] ?? '')).' (telegram:'.$payload['sender_id'].')',
                recipients: ['telegram:'.$chat->chat_id],
                cc: [],
                subject: $chat->title.' · '.mb_substr(strtok($payload['text'], "\n") ?: $payload['text'], 0, 120),
                body: $payload['text'],
                receivedAt: CarbonImmutable::createFromTimestampUTC($payload['date']),
                headers: array_filter(['message-id' => $externalId, 'in-reply-to' => $replyId]),
                metadata: [
                    'telegram_chat_id' => $chat->chat_id,
                    'telegram_sender_id' => $payload['sender_id'],
                    'outgoing' => (bool) ($payload['outgoing'] ?? false),
                    'telegram_thread_key' => $thread,
                    'discussion_status' => 'pending',
                ],
            ));
            $message = $result['message'];
            if ($result['created']) {
                $message->update(['user_id' => $chat->user_id, 'project_id' => $chat->project_id]);
                if ($chat->project_id !== null && $message->conversation?->project_id === null) {
                    $message->conversation?->update(['project_id' => $chat->project_id]);
                }
            }
            // Also dispatch on replay: if the previous process died before dispatch, no message is lost.
            OrganizeTelegramDiscussionsJob::dispatch($chat->id)->delay(now()->addSeconds((int) config('telegram.discussions.pause_seconds', 45)))->afterCommit();

            return $message;
        });
    }
}
