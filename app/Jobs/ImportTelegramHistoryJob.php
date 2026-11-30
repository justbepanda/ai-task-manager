<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\TelegramChat;
use App\Telegram\ImportTelegramMessage;
use App\Telegram\TelegramConnection;
use App\Telegram\TelegramHistorySource;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class ImportTelegramHistoryJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    public function __construct(public int $chatId, public int $limit = 100) {}

    public function uniqueId(): string
    {
        return 'telegram-history:'.$this->chatId;
    }

    public static function statusKey(int $chatId): string
    {
        return 'telegram-history-status:'.$chatId;
    }

    public function handle(TelegramHistorySource $source, ImportTelegramMessage $import): void
    {
        $chat = TelegramChat::query()->find($this->chatId);
        if (! $chat?->is_active) {
            Cache::put(self::statusKey($this->chatId), 'Импорт остановлен: приём чата выключен.', 3600);

            return;
        }
        app(TelegramConnection::class)->load();
        if ((int) config('telegram.owner_user_id') !== $chat->user_id) {
            Cache::put(self::statusKey($chat->id), 'Импорт недоступен: чат принадлежит другому аккаунту.', 3600);

            return;
        }
        Cache::put(self::statusKey($chat->id), 'Загружается история…', 3600);
        $result = $source->recent($chat, max(1, min(100, $this->limit)));
        $names = [];
        foreach ($result['users'] ?? [] as $user) {
            $names[$user['id']] = trim(($user['first_name'] ?? '').' '.($user['last_name'] ?? ''));
        }
        $processed = 0;
        $messages = collect($result['messages'] ?? [])->sortBy('id');
        foreach ($messages as $row) {
            if (($row['_'] ?? '') !== 'message' || trim((string) ($row['message'] ?? '')) === '') {
                continue;
            }
            $from = $row['from_id'] ?? $row['peer_id'] ?? [];
            $sender = $from['user_id'] ?? (isset($from['channel_id']) ? -1000000000000 - $from['channel_id'] : -($from['chat_id'] ?? 0));
            $reply = $row['reply_to'] ?? [];
            $import->handle($chat, [
                'id' => $row['id'], 'sender_id' => $sender, 'sender_name' => $names[$sender] ?? '',
                'text' => $row['message'], 'date' => $row['date'], 'outgoing' => (bool) ($row['out'] ?? false),
                'reply_to_id' => $reply['reply_to_msg_id'] ?? null,
                'topic_id' => ($reply['forum_topic'] ?? false) ? ($reply['reply_to_top_id'] ?? $reply['reply_to_msg_id'] ?? null) : null,
            ]);
            $processed++;
        }
        Cache::put(self::statusKey($chat->id), 'История загружена: '.$processed.' текстовых сообщений. Дубликаты не создаются. Анализ выполняется в очереди.', 3600);
    }

    public function failed(?\Throwable $exception): void
    {
        $message = str_contains($exception?->getMessage() ?? '', 'FLOOD_WAIT')
            ? 'Telegram ограничил частоту запросов. Повторите импорт позже.'
            : 'Не удалось загрузить историю. Проверьте подключение Telegram и повторите позже.';
        Cache::put(self::statusKey($this->chatId), $message, 3600);
    }
}
