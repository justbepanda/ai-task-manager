<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Classification\ClassifyAndMatchMessage;
use App\Domain\Tasks\ResolveOrCreateProjectTask;
use App\Enums\MailSource;
use App\Jobs\ClassifyMessageJob;
use App\Jobs\ImportTelegramHistoryJob;
use App\Jobs\OrganizeTelegramDiscussionsJob;
use App\Models\Message;
use App\Models\Project;
use App\Models\TelegramChat;
use App\Telegram\ImportTelegramMessage;
use App\Telegram\TelegramConnection;
use App\Telegram\TelegramHistorySource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TelegramAccountIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function chat(array $overrides = []): TelegramChat
    {
        return TelegramChat::query()->create(array_merge([
            'user_id' => $this->makeAdmin()->id,
            'chat_id' => -100123456,
            'title' => 'РБИ рабочая группа',
            'project_id' => Project::factory()->create()->id,
            'is_active' => true,
        ], $overrides));
    }

    private function payload(int $id, array $overrides = []): array
    {
        return array_merge([
            'id' => $id, 'sender_id' => 123, 'sender_name' => 'Инна',
            'text' => 'Когда можно проверить?', 'date' => now()->timestamp,
            'outgoing' => false, 'reply_to_id' => null, 'topic_id' => null,
        ], $overrides);
    }

    #[Test]
    public function imports_personal_account_message_once_and_keeps_selected_project(): void
    {
        Queue::fake();
        $chat = $this->chat();
        $import = app(ImportTelegramMessage::class);
        $first = $import->handle($chat, $this->payload(1));
        $again = $import->handle($chat, $this->payload(1));
        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, Message::query()->count());
        $this->assertSame(MailSource::Telegram, $first->source);
        $this->assertSame($chat->user_id, $first->user_id);
        $this->assertStringContainsString('Инна', $first->sender);
        Queue::assertPushed(OrganizeTelegramDiscussionsJob::class);
        Queue::assertNotPushed(ClassifyMessageJob::class);
        $classified = app(ClassifyAndMatchMessage::class)->handle($first)['message'];
        $this->assertSame($chat->project_id, $classified->project_id);
    }

    #[Test]
    public function replies_share_a_task_but_other_chats_do_not_collide(): void
    {
        Queue::fake();
        $chat = $this->chat();
        $import = app(ImportTelegramMessage::class);
        $first = $import->handle($chat, $this->payload(1));
        $reply = $import->handle($chat, $this->payload(2, ['reply_to_id' => 1, 'outgoing' => true]));
        $otherChat = $this->chat(['chat_id' => -100987654]);
        $other = $import->handle($otherChat, $this->payload(1));
        $this->assertSame($first->conversation_id, $reply->conversation_id);
        $this->assertNotSame($first->conversation_id, $other->conversation_id);
        $resolver = app(ResolveOrCreateProjectTask::class);
        $this->assertNull($resolver->handle($first));
        $this->assertNull($resolver->handle($reply));
        $this->assertNull($resolver->handle($other));
        $this->assertSame('pending', $first->metadata['discussion_status']);

    }

    #[Test]
    public function forum_topic_groups_messages_without_explicit_replies(): void
    {
        Queue::fake();
        $chat = $this->chat();
        $import = app(ImportTelegramMessage::class);
        $first = $import->handle($chat, $this->payload(1, ['topic_id' => 50]));
        $second = $import->handle($chat, $this->payload(2, ['topic_id' => 50]));
        $other = $import->handle($chat, $this->payload(3, ['topic_id' => 60]));
        $this->assertSame($first->conversation_id, $second->conversation_id);
        $this->assertNotSame($first->conversation_id, $other->conversation_id);
    }

    #[Test]
    public function disabled_chats_and_empty_messages_are_not_imported(): void
    {
        Queue::fake();
        $chat = $this->chat(['is_active' => false]);
        $this->assertNull(app(ImportTelegramMessage::class)->handle($chat, $this->payload(1)));
        $chat->update(['is_active' => true]);
        $this->assertNull(app(ImportTelegramMessage::class)->handle($chat, $this->payload(1, ['text' => ''])));
        $this->assertSame(0, Message::query()->count());
        Queue::assertNothingPushed();
    }

    #[Test]
    public function account_is_not_contacted_without_configuration(): void
    {
        config(['telegram.api_id' => 0]);
        $this->artisan('telegram:account listen')->expectsOutputToContain('Не удалось подключить Telegram')->assertFailed();
    }

    #[Test]
    public function admin_can_select_chats_and_cannot_toggle_another_users_chat(): void
    {
        $admin = $this->makeAdmin();
        $this->screen('platform.telegram')->actingAs($admin)->display()->assertOk()->assertSee('Личный аккаунт');
        $this->screen('platform.telegram')->actingAs($admin)->method('saveChat', [
            'chat' => ['chat_id' => '-100777', 'title' => 'Рабочий чат', 'project_id' => null],
        ])->assertOk();
        $this->assertDatabaseHas('telegram_chats', ['user_id' => $admin->id, 'chat_id' => -100777]);
        $foreign = $this->chat();
        $this->screen('platform.telegram')->actingAs($admin)->method('toggleChat', ['chatId' => $foreign->id])->assertNotFound();
    }

    #[Test]
    public function chat_fields_do_not_block_account_connection_and_chat_can_be_selected(): void
    {
        $admin = $this->makeAdmin();
        $this->screen('platform.telegram')->actingAs($admin)->display()->assertOk()
            ->assertSee('Загрузить чаты из Telegram')->assertSee('Выберите чат');
        $this->withSession(['telegram.dialogs' => ['-100555' => 'Группа проекта']]);
        $this->screen('platform.telegram')->actingAs($admin)->method('saveChat', [
            'chat' => ['selected_id' => '-100555'],
        ])->assertOk();
        $this->assertDatabaseHas('telegram_chats', ['user_id' => $admin->id, 'chat_id' => -100555, 'title' => 'Группа проекта']);
    }

    #[Test]
    public function code_error_remains_visible_below_phone_on_page_reload(): void
    {
        $admin = $this->makeAdmin();
        $this->withSession(['telegram.code_status' => ['type' => 'error', 'message' => 'Telegram не принял номер телефона.']]);
        $this->screen('platform.telegram')->actingAs($admin)->display()->assertOk()
            ->assertSee('telegram-code-status')->assertSee('Telegram не принял номер телефона.');
    }

    #[Test]
    public function history_import_is_chronological_and_idempotent(): void
    {
        Queue::fake();
        $chat = $this->chat();
        config(['telegram.owner_user_id' => $chat->user_id]);
        $connection = \Mockery::mock(new TelegramConnection);
        $connection->shouldReceive('load');
        $this->app->instance(TelegramConnection::class, $connection);
        $source = new class extends TelegramHistorySource
        {
            public function recent(TelegramChat $chat, int $limit): array
            {
                return ['users' => [['id' => 123, 'first_name' => 'Инна']], 'messages' => [
                    ['_' => 'message', 'id' => 2, 'from_id' => ['user_id' => 123], 'message' => 'Ответ', 'date' => time(), 'reply_to' => ['reply_to_msg_id' => 1]],
                    ['_' => 'message', 'id' => 1, 'from_id' => ['user_id' => 123], 'message' => 'Вопрос', 'date' => time() - 60],
                    ['_' => 'messageService', 'id' => 3],
                ]];
            }
        };
        $job = new ImportTelegramHistoryJob($chat->id, 50);
        $job->handle($source, app(ImportTelegramMessage::class));
        $job->handle($source, app(ImportTelegramMessage::class));
        $this->assertSame(2, Message::query()->count());
        $this->assertSame(1, Message::query()->distinct()->count('conversation_id'));
        $this->assertStringContainsString('История загружена: 2', Cache::get($job::statusKey($chat->id)));
    }

    #[Test]
    public function history_can_only_be_queued_for_own_chat(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $chat = $this->chat(['user_id' => $admin->id]);
        $this->screen('platform.telegram')->actingAs($admin)->display()->assertOk()->assertSee('Загрузить историю');
        $this->screen('platform.telegram')->actingAs($admin)->method('loadHistory', ['chatId' => $chat->id, 'history' => ['limit' => 50]])->assertOk();
        Queue::assertPushed(ImportTelegramHistoryJob::class, fn ($job) => $job->chatId === $chat->id && $job->limit === 50);
        $foreign = $this->chat();
        $this->screen('platform.telegram')->actingAs($admin)->method('loadHistory', ['chatId' => $foreign->id])->assertNotFound();
    }
}
