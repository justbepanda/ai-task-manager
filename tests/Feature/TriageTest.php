<?php

namespace Tests\Feature;

use App\Domain\Tasks\ProjectTaskService;
use App\Domain\Tasks\ResolveOrCreateProjectTask;
use App\Domain\Triage\AssignMessageChain;
use App\Enums\MailSource;
use App\Enums\MessageClassification;
use App\Enums\TaskWorkflowStatus;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TriageTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigns_entire_tracker_chain_across_email_threads(): void
    {
        Queue::fake();
        $project = Project::factory()->create();
        $first = Message::factory()->create(['classification' => MessageClassification::Technical, 'project_id' => null, 'subject' => 'Уведомление Задача: Форма бронирования']);
        $second = Message::factory()->create(['classification' => MessageClassification::Technical, 'project_id' => null, 'subject' => 'Re: Уведомление Задача: Форма бронирования']);
        $task = app(AssignMessageChain::class)->assign($first, $project, null);
        $this->assertSame($task->id, $second->fresh()->project_task_id);
        $this->assertSame($project->id, $first->fresh()->project_id);
        $next = Message::factory()->create(['classification' => MessageClassification::Technical, 'project_id' => null, 'subject' => 'Уведомление Задача: Форма бронирования']);
        $this->assertSame($task->id, app(ResolveOrCreateProjectTask::class)->handle($next)->id);
    }

    public function test_whole_conversation_moves_and_future_project_context_is_updated(): void
    {
        Queue::fake();
        $project = Project::factory()->create();
        $conversation = Conversation::query()->create(['external_thread_id' => 'triage', 'subject' => 'Вопрос']);
        $first = Message::factory()->create(['conversation_id' => $conversation->id, 'project_id' => null, 'classification' => MessageClassification::Client]);
        $second = Message::factory()->create(['conversation_id' => $conversation->id, 'project_id' => null, 'classification' => MessageClassification::Client]);
        $task = app(ProjectTaskService::class)->createManual($project->id, 'Существующая задача', TaskWorkflowStatus::InProgress);
        $admin = $this->makeAdmin();
        $this->screen('platform.messages.assign')->actingAs($admin)->method('assignChain', [
            'message_id' => $first->id,
            'assignments' => [$first->id => ['project_id' => $project->id, 'task_id' => $task->id]],
        ])->assertOk();
        $this->assertSame($task->id, $second->fresh()->project_task_id);
        $this->assertSame($project->id, $conversation->fresh()->project_id);
        $this->screen('platform.messages.assign')->actingAs($admin)->display()->assertOk()->assertSee('Всё разобрано');
    }

    public function test_rejects_task_from_another_project_without_partial_changes(): void
    {
        Queue::fake();
        $project = Project::factory()->create();
        $other = Project::factory()->create();
        $task = app(ProjectTaskService::class)->createManual($other->id, 'Чужой проект', TaskWorkflowStatus::NeedsReply);
        $message = Message::factory()->create(['project_id' => null]);
        try {
            app(AssignMessageChain::class)->assign($message, $project, $task);
            $this->fail('Project mismatch accepted');
        } catch (ValidationException) {
            $this->assertNull($message->fresh()->project_id);
            $this->assertNull($message->fresh()->project_task_id);
        }
    }

    public function test_task_history_shows_latest_email_and_telegram_first(): void
    {
        $project = Project::factory()->create();
        $task = app(ProjectTaskService::class)->createManual($project->id, 'Общая задача', TaskWorkflowStatus::NeedsReply);
        Message::factory()->create(['project_task_id' => $task->id, 'source' => MailSource::Telegram, 'subject' => 'Ответ в Telegram', 'body' => 'Текст Telegram', 'received_at' => now()]);
        Message::factory()->create(['project_task_id' => $task->id, 'source' => MailSource::Yandex, 'subject' => 'Письмо клиента', 'body' => 'Текст письма', 'received_at' => now()->subDay()]);
        $this->screen('platform.tasks.view', ['task' => $task->id])->actingAs($this->makeAdmin())->display()->assertOk()
            ->assertSee('Общая история: почта и Telegram')->assertSeeInOrder(['Ответ в Telegram', 'Письмо клиента'])
            ->assertSee('Текст Telegram')->assertSee('Текст письма');
    }
}
