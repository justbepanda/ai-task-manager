<?php

namespace Tests\Feature;

use App\Domain\Tasks\ProjectTaskService;
use App\Enums\TaskWorkflowStatus;
use App\Models\ManagerAction;
use App\Models\Message;
use App\Models\Project;
use App\Orchid\Screens\Task\ProjectTaskEditScreen;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class ManagerWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_puts_decisions_and_urgent_tasks_before_settings_and_closed_work(): void
    {
        $project = Project::factory()->create(['name' => 'Проект менеджера']);
        $service = app(ProjectTaskService::class);
        $closed = $service->createManual($project->id, 'Закрытая свежая задача', TaskWorkflowStatus::Closed);
        $closed->update(['last_message_at' => now()]);
        $urgent = $service->createManual($project->id, 'Старая срочная задача', TaskWorkflowStatus::NeedsReply);
        $urgent->update(['last_message_at' => now()->subMonth()]);
        $message = Message::factory()->create(['project_id' => $project->id, 'project_task_id' => $urgent->id]);
        ManagerAction::create(['project_id' => $project->id, 'message_id' => $message->id, 'action_type' => 'review', 'status' => 'pending', 'reason' => 'Нужно согласовать бюджет']);
        $response = $this->screen('platform.projects.edit', ['project' => $project->id])->actingAs($this->makeAdmin())->display();
        $response->assertOk()->assertSeeInOrder(['Состояние проекта', 'Ваши следующие действия', 'Нужно согласовать бюджет', 'Задачи проекта', 'Старая срочная задача', 'Закрытая свежая задача', 'Настройки проекта']);
        $other = Project::factory()->create();
        ManagerAction::create(['project_id' => $other->id, 'action_type' => 'review', 'status' => 'pending', 'reason' => 'Чужое действие']);
        $this->screen('platform.projects.edit', ['project' => $project->id])->actingAs($this->makeAdmin())->display()->assertDontSee('Чужое действие');
        if (getenv('WORKSPACE_PREVIEW')) {
            file_put_contents('/var/www/storage/app/private/project-workspace-preview.html', $response->getContent());
        }
    }

    public function test_task_first_page_shows_newest_messages_and_escapes_untrusted_content(): void
    {
        $task = app(ProjectTaskService::class)->createManual(null, 'Рабочая задача', TaskWorkflowStatus::NeedsReply);
        foreach (range(1, 32) as $index) {
            Message::factory()->create(['project_task_id' => $task->id, 'subject' => 'Письмо номер '.$index, 'body' => 'Полный текст '.$index,
                'ai_summary' => 'Итог '.$index, 'received_at' => now()->subMinutes(33 - $index)]);
        }
        Message::factory()->create(['project_task_id' => $task->id, 'source' => 'telegram', 'subject' => 'Свежий ответ Telegram',
            'body' => '<script>alert("untrusted")</script>', 'ai_summary' => 'Нужна проверка результата', 'received_at' => now()]);
        $response = $this->screen('platform.tasks.view', ['task' => $task->id])->actingAs($this->makeAdmin())->display();
        $response->assertOk()->assertSeeInOrder(['Последнее по задаче', 'Нужна проверка результата', 'Сменить статус', 'Ваши следующие действия', 'Общая история: почта и Telegram', 'Свежий ответ Telegram', 'Письмо номер 32'])
            ->assertSee('Страница 1 из 2')->assertDontSee('Письмо номер 1<', false)->assertSee('&lt;script&gt;', false)->assertDontSee('<script>alert("untrusted")</script>', false);
        if (getenv('WORKSPACE_PREVIEW')) {
            file_put_contents('/var/www/storage/app/private/task-workspace-preview.html', $response->getContent());
        }
    }

    public function test_quick_status_uses_workflow_service_and_rejects_invalid_status(): void
    {
        $task = app(ProjectTaskService::class)->createManual(null, 'Проверить результат', TaskWorkflowStatus::NeedsReply);
        $admin = $this->makeAdmin();
        $this->screen('platform.tasks.view', ['task' => $task->id])->actingAs($admin)->method('changeStatus', ['status' => 'closed'])->assertSuccessful();
        $this->assertSame(TaskWorkflowStatus::Closed, $task->fresh()->workflow_status);
        $this->assertTrue($task->fresh()->workflow_locked);
        $this->assertNotNull($task->fresh()->closed_at);
        $this->actingAs($admin)->postJson(route('platform.tasks.view', ['task' => $task->id, 'method' => 'changeStatus']), ['status' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors(['status']);
        $this->assertSame(TaskWorkflowStatus::Closed, $task->fresh()->workflow_status);
    }

    public function test_project_settings_and_memory_controls_return_to_project(): void
    {
        $project = Project::factory()->create();
        $admin = $this->makeAdmin();
        $this->screen('platform.projects.edit', ['project' => $project->id])->actingAs($admin)->method('save', ['project' => ['name' => 'Обновлённый проект', 'status' => 'active']])->assertSuccessful();
        $this->assertSame('Обновлённый проект', $project->fresh()->name);
        $this->screen('platform.projects.edit', ['project' => $project->id])->actingAs($admin)->method('addMemory', ['memory' => ['kind' => 'note', 'body' => 'Особое правило клиента']])->assertSuccessful();
        $fact = $project->memoryFacts()->firstOrFail();
        $this->screen('platform.projects.edit', ['project' => $project->id])->actingAs($admin)->method('toggleMemoryPin', ['fact' => $fact->id])->assertSuccessful();
        $this->assertFalse($fact->fresh()->pinned);
        $this->screen('platform.projects.edit', ['project' => $project->id])->actingAs($admin)->method('deleteMemory', ['fact' => $fact->id])->assertSuccessful();
        $this->assertNull($fact->fresh());
    }

    public function test_create_task_from_project_preselects_only_an_existing_project(): void
    {
        $project = Project::factory()->create();
        $screen = app(ProjectTaskEditScreen::class);
        $data = $screen->query(Request::create('/', 'GET', ['project_id' => $project->id]));
        $this->assertSame($project->id, $data['task']['project_id']);
        $data = $screen->query(Request::create('/', 'GET', ['project_id' => 999999]));
        $this->assertNull($data['task']['project_id']);
    }
}
