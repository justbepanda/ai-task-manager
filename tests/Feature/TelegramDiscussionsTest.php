<?php

namespace Tests\Feature;

use App\Domain\Tasks\AttachMessagesToProjectTask;
use App\Domain\Tasks\ProjectTaskService;
use App\Enums\MessageProcessingStatus;
use App\Enums\ProjectTaskSource;
use App\Enums\TaskWorkflowStatus;
use App\Hermes\Contracts\LlmProvider;
use App\Jobs\AnalyzeMessageJob;
use App\Jobs\OrganizeTelegramDiscussionsJob;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Models\TelegramChat;
use App\Models\User;
use App\Telegram\ImportTelegramMessage;
use App\Telegram\OrganizeTelegramDiscussions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class TelegramDiscussionsTest extends TestCase
{
    use RefreshDatabase;

    private function chat(): TelegramChat
    {
        Queue::fake();

        return TelegramChat::query()->create(['user_id' => $this->makeAdmin()->id, 'chat_id' => -100123, 'title' => 'РБИ', 'project_id' => Project::factory()->create()->id, 'is_active' => true]);
    }

    private function message(TelegramChat $chat, int $id, string $text): Message
    {
        return app(ImportTelegramMessage::class)->handle($chat, ['id' => $id, 'sender_id' => 10, 'sender_name' => 'Инна', 'text' => $text, 'date' => now()->timestamp + $id, 'outgoing' => false]);
    }

    private function group(array $ids, int $projectId, ?int $taskId, string $decision = 'existing', float $confidence = 0.96): array
    {
        return ['message_ids' => $ids, 'title' => 'Проверка бронирования', 'conversation_id' => null, 'project_id' => $projectId, 'task_id' => $taskId, 'decision' => $decision, 'confidence' => $confidence, 'reason' => 'Продолжение обсуждения формы бронирования.'];
    }

    private function runProposal(TelegramChat $chat, array $groups): void
    {
        $llm = Mockery::mock(LlmProvider::class);
        $llm->shouldReceive('completeJson')->once()->andReturn(['discussions' => $groups]);
        (new OrganizeTelegramDiscussions($llm))->handle($chat);
    }

    public function test_multiple_messages_become_one_discussion_on_existing_task(): void
    {
        $chat = $this->chat();
        $task = app(ProjectTaskService::class)->createManual($chat->project_id, 'Форма бронирования', TaskWorkflowStatus::InProgress);
        $a = $this->message($chat, 1, 'Форма бронирования не работает');
        $b = $this->message($chat, 2, 'Исправление на стенде, проверьте');
        $c = $this->message($chat, 3, 'Спасибо');
        $this->runProposal($chat, [$this->group([$a->id, $b->id, $c->id], $chat->project_id, $task->id)]);
        $this->assertSame(1, ProjectTask::query()->count());
        $this->assertSame(3, $task->messages()->count());
        $this->assertSame($a->fresh()->conversation_id, $c->fresh()->conversation_id);
        $this->assertSame('assigned', $b->fresh()->metadata['discussion_status']);
        Queue::assertPushed(AnalyzeMessageJob::class, 1);
    }

    public function test_adjacent_different_topics_are_split_and_low_confidence_is_reviewed(): void
    {
        $chat = $this->chat();
        $task = app(ProjectTaskService::class)->createManual($chat->project_id, 'Форма бронирования', TaskWorkflowStatus::InProgress);
        $a = $this->message($chat, 1, 'Бронирование проверено');
        $b = $this->message($chat, 2, 'Что с интеграцией CRM?');
        $this->runProposal($chat, [$this->group([$a->id], $chat->project_id, $task->id), $this->group([$b->id], $chat->project_id, $task->id, 'existing', 0.4)]);
        $this->assertNotSame($a->fresh()->conversation_id, $b->fresh()->conversation_id);
        $this->assertNull($b->fresh()->project_task_id);
        $this->assertSame(MessageProcessingStatus::NeedsManual, $b->fresh()->processing_status);
        $this->screen('platform.messages.assign')->actingAs($chat->user_id ? User::find($chat->user_id) : $this->makeAdmin())->display()->assertOk()->assertSee('Продолжение обсуждения формы бронирования.');
    }

    public function test_invented_task_or_incomplete_partition_is_rejected_without_writes(): void
    {
        $chat = $this->chat();
        $a = $this->message($chat, 1, 'Вопрос');
        $b = $this->message($chat, 2, 'Уточнение');
        try {
            $this->runProposal($chat, [$this->group([$a->id], $chat->project_id, 999999)]);
            $this->fail('Invalid proposal accepted');
        } catch (ValidationException) {
            $this->assertSame('pending', $a->fresh()->metadata['discussion_status']);
            $this->assertNull($b->fresh()->project_task_id);
            $this->assertSame(0, ProjectTask::query()->count());
        }
    }

    public function test_new_work_creates_one_task_while_context_only_creates_none(): void
    {
        $chat = $this->chat();
        $a = $this->message($chat, 1, 'Пожалуйста, исправьте форму бронирования');
        $b = $this->message($chat, 2, 'Всем доброго утра');
        $this->runProposal($chat, [$this->group([$a->id], $chat->project_id, null, 'new'), $this->group([$b->id], $chat->project_id, null, 'context_only')]);
        $this->assertSame(1, ProjectTask::query()->count());
        $this->assertNotNull($a->fresh()->project_task_id);
        $this->assertSame('context_only', $b->fresh()->metadata['discussion_status']);
        $this->screen('platform.messages.assign')->actingAs(User::find($chat->user_id))->display()->assertOk()->assertSee('Всё разобрано');
    }

    public function test_manual_assignment_is_preserved_on_import_replay(): void
    {
        $chat = $this->chat();
        $message = $this->message($chat, 1, 'Вопрос');
        $task = app(ProjectTaskService::class)->createManual($chat->project_id, 'Ручная задача', TaskWorkflowStatus::NeedsReply);
        app(AttachMessagesToProjectTask::class)->attach($task, [$message->id]);
        $this->message($chat, 1, 'Вопрос');
        $this->assertSame('assigned', $message->fresh()->metadata['discussion_status']);
        $this->assertSame($task->id, $message->fresh()->project_task_id);
        $this->assertSame(0, app(OrganizeTelegramDiscussions::class)->pending($chat)->count());
    }

    public function test_pending_messages_do_not_appear_in_triage_and_failure_is_grouped(): void
    {
        $chat = $this->chat();
        $a = $this->message($chat, 1, 'Первое сообщение');
        $b = $this->message($chat, 2, 'Уточнение');
        $this->screen('platform.messages.assign')->actingAs(User::find($chat->user_id))->display()->assertOk()->assertSee('Помощник собирает обсуждения Telegram');
        app(OrganizeTelegramDiscussions::class)->markReview($chat);
        $this->assertSame($a->fresh()->conversation_id, $b->fresh()->conversation_id);
        $this->assertSame('review', $a->fresh()->metadata['discussion_status']);
    }

    public function test_discussion_can_continue_after_a_day_on_the_same_task(): void
    {
        $chat = $this->chat();
        $task = app(ProjectTaskService::class)->createManual($chat->project_id, 'Бронирование', TaskWorkflowStatus::InProgress);
        $older = $this->message($chat, 1, 'Вчера обсуждали бронирование');
        $older->update(['received_at' => now()->subDay(), 'project_task_id' => $task->id,
            'metadata' => array_merge($older->metadata, ['discussion_status' => 'assigned'])]);
        $next = $this->message($chat, 2, 'Вернёмся к вчерашнему вопросу, фикс готов?');
        $group = $this->group([$next->id], $chat->project_id, $task->id);
        $group['conversation_id'] = $older->conversation_id;
        $this->runProposal($chat, [$group]);
        $this->assertSame($older->conversation_id, $next->fresh()->conversation_id);
        $this->assertSame($task->id, $next->fresh()->project_task_id);
    }

    public function test_missing_message_in_partition_is_rejected(): void
    {
        $chat = $this->chat();
        $a = $this->message($chat, 1, 'Первое сообщение');
        $b = $this->message($chat, 2, 'Второе сообщение');
        try {
            $this->runProposal($chat, [$this->group([$a->id], $chat->project_id, null, 'new')]);
            $this->fail('Incomplete partition accepted');
        } catch (ValidationException) {
            $this->assertSame('pending', $b->fresh()->metadata['discussion_status']);
            $this->assertSame(0, ProjectTask::query()->count());
        }
    }

    public function test_old_single_message_tasks_are_not_used_as_candidates(): void
    {
        $chat = $this->chat();
        $message = $this->message($chat, 1, 'Нужно исправить форму');
        $old = app(ProjectTaskService::class)->createManual($chat->project_id, 'Старая отдельная реплика', TaskWorkflowStatus::NeedsReply);
        $old->update(['source' => ProjectTaskSource::Telegram, 'workflow_locked' => false]);
        $message->update(['project_task_id' => $old->id]);
        $llm = Mockery::mock(LlmProvider::class);
        $llm->shouldReceive('completeJson')->once()->andReturnUsing(function ($system, $user) use ($message, $chat): array {
            $context = json_decode($user, true);
            $this->assertSame([], $context['candidate_task_ids']);
            $this->assertArrayNotHasKey('task_id', $context['messages'][0]);
            $this->assertArrayNotHasKey('conversation_id', $context['messages'][0]);

            return ['discussions' => [$this->group([$message->id], $chat->project_id, null, 'new')]];
        });
        (new OrganizeTelegramDiscussions($llm))->handle($chat);
        $this->assertSame(1, ProjectTask::query()->count());
        $this->assertNotSame($old->id, $message->fresh()->project_task_id);
    }

    public function test_unknown_task_is_not_applied_but_valid_discussion_is_kept_for_review(): void
    {
        $chat = $this->chat();
        $a = $this->message($chat, 1, 'Вопрос по бронированию');
        $b = $this->message($chat, 2, 'Уточнение');
        $this->runProposal($chat, [$this->group([$a->id, $b->id], $chat->project_id, 999999)]);
        $this->assertSame('review', $a->fresh()->metadata['discussion_status']);
        $this->assertNull($a->fresh()->project_task_id);
        $this->assertSame($a->fresh()->conversation_id, $b->fresh()->conversation_id);
        $this->assertSame(0, ProjectTask::query()->count());
    }

    public function test_continuous_messages_do_not_delay_processing_indefinitely(): void
    {
        $chat = $this->chat();
        $first = $this->message($chat, 1, 'Старый вопрос');
        $first->forceFill(['created_at' => now()->subMinutes(4)])->save();
        $this->message($chat, 2, 'Новая реплика');
        $organizer = Mockery::mock(OrganizeTelegramDiscussions::class, [Mockery::mock(LlmProvider::class)])->makePartial();
        $organizer->shouldReceive('handle')->once()->andReturnUsing(function () use ($chat): void {
            app(OrganizeTelegramDiscussions::class)->pending($chat)->each(function ($message): void {
                $message->update(['metadata' => array_merge($message->metadata, ['discussion_status' => 'review'])]);
            });
        });
        (new OrganizeTelegramDiscussionsJob($chat->id))->handle($organizer);
    }
}
