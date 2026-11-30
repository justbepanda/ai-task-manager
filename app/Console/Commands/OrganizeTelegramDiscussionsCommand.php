<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\OrganizeTelegramDiscussionsJob;
use App\Models\Message;
use App\Models\TelegramChat;
use Illuminate\Console\Command;

class OrganizeTelegramDiscussionsCommand extends Command
{
    protected $signature = 'telegram:organize-discussions {--chat= : ID записи выбранного чата}';

    protected $description = 'Собрать ранее импортированную историю Telegram в обсуждения, сохраняя ручные назначения';

    public function handle(): int
    {
        $count = 0;
        $chats = TelegramChat::query()->where('is_active', true);
        if ($this->option('chat')) {
            $chats->whereKey((int) $this->option('chat'));
        }
        foreach ($chats->get() as $chat) {
            $changed = 0;
            Message::query()->where('source', 'telegram')->where('user_id', $chat->user_id)
                ->where('metadata->telegram_chat_id', $chat->chat_id)
                ->whereDoesntHave('analysisCorrections', fn ($q) => $q->where('field', 'project_task_id'))
                ->where(fn ($q) => $q->whereNull('metadata->discussion_status')->orWhere('metadata->discussion_status', 'pending'))
                ->each(function ($message) use (&$changed): void {
                    $metadata = $message->metadata ?? [];
                    $metadata['discussion_status'] = 'pending';
                    $message->update(['metadata' => $metadata]);
                    $changed++;
                });
            if ($changed > 0) {
                OrganizeTelegramDiscussionsJob::dispatch($chat->id)->delay(now()->addSeconds(45));
                $count += $changed;
            }
        }
        $this->info('В очередь группировки передано сообщений: '.$count);

        return self::SUCCESS;
    }
}
