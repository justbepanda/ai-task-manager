<?php

namespace Tests\Feature;

use App\Domain\Tasks\ProjectTaskService;
use App\Enums\TaskWorkflowStatus;
use App\Models\ManagerAction;
use App\Models\Message;
use App\Models\Project;
use App\Orchid\Screens\DashboardScreen;
use App\Orchid\Screens\Task\ProjectTaskListScreen;
use App\Support\AdminTag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class ManagerTablesAndDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_focuses_on_decisions_and_preserves_access_to_all_work(): void
    {
        $project = Project::factory()->create();
        $service = app(ProjectTaskService::class);
        $reply = $service->createManual($project->id, 'Ответить клиенту', TaskWorkflowStatus::NeedsReply);
        $testing = $service->createManual($project->id, 'Проверить результат', TaskWorkflowStatus::NeedsTesting);
        $regular = $service->createManual($project->id, 'Работа специалиста', TaskWorkflowStatus::InProgress);
        $decision = $service->createManual($project->id, 'Нужно решение', TaskWorkflowStatus::InProgress);
        $closed = $service->createManual($project->id, 'Закрытая работа', TaskWorkflowStatus::Closed);
        $message = Message::factory()->create(['project_id' => $project->id, 'project_task_id' => $decision->id]);
        ManagerAction::create(['project_id' => $project->id, 'message_id' => $message->id, 'action_type' => 'review', 'status' => 'pending']);
        $screen = app(DashboardScreen::class);
        $data = $screen->query(Request::create('/'));
        $this->assertEqualsCanonicalizing([$reply->id, $testing->id, $decision->id], $data['tasks']->pluck('id')->all());
        $this->assertSame('attention', $data['filter']['focus']);
        $data = $screen->query(Request::create('/', 'GET', ['filter' => ['focus' => 'all']]));
        $this->assertSame(5, $data['tasks']->total());
        $this->screen('platform.main')->actingAs($this->makeAdmin())->display()->assertOk()
            ->assertSee('Требует внимания')->assertSee('Решений ожидают')->assertDontSee('Закрытая работа')->assertDontSee('Работа специалиста');
    }

    public function test_project_scope_counts_and_metric_links_keep_selected_project(): void
    {
        $one = Project::factory()->create();
        $two = Project::factory()->create();
        $service = app(ProjectTaskService::class);
        $service->createManual($one->id, 'Ответ первого проекта', TaskWorkflowStatus::NeedsReply);
        $service->createManual($one->id, 'Проверка первого проекта', TaskWorkflowStatus::NeedsTesting);
        $service->createManual($two->id, 'Чужая задача', TaskWorkflowStatus::NeedsReply);
        $data = app(ProjectTaskListScreen::class)->query(Request::create('/', 'GET', ['filter' => ['project_id' => $one->id, 'workflow_status' => 'needs_testing']]));
        $this->assertSame(1, $data['workflow']['needs_reply']['value']);
        $this->assertSame(1, $data['workflow']['needs_testing']['value']);
        $this->assertSame(1, $data['tasks']->total());
        parse_str(parse_url($data['workflow']['needs_reply']['url'], PHP_URL_QUERY), $query);
        $this->assertEquals($one->id, $query['filter']['project_id']);
        $this->assertSame('all', $query['filter']['focus']);
    }

    public function test_unassigned_focus_does_not_include_closed_or_assigned_tasks(): void
    {
        $service = app(ProjectTaskService::class);
        $active = $service->createManual(null, 'Назначить проект', TaskWorkflowStatus::InProgress);
        $service->createManual(null, 'Закрытая без проекта', TaskWorkflowStatus::Closed);
        $service->createManual(Project::factory()->create()->id, 'Уже назначена', TaskWorkflowStatus::InProgress);
        $data = app(DashboardScreen::class)->query(Request::create('/', 'GET', ['filter' => ['focus' => 'unassigned']]));
        $this->assertSame([$active->id], $data['tasks']->pluck('id')->all());
    }

    public function test_task_row_uses_actual_latest_context_and_safe_atomic_tags(): void
    {
        $task = app(ProjectTaskService::class)->createManual(null, 'Задача с контекстом', TaskWorkflowStatus::NeedsReply);
        Message::factory()->create(['project_task_id' => $task->id, 'received_at' => now(), 'ai_summary' => 'Актуальный контекст']);
        Message::factory()->create(['project_task_id' => $task->id, 'received_at' => now()->subDay(), 'ai_summary' => 'Устаревший контекст']);
        $this->screen('platform.tasks')->actingAs($this->makeAdmin())->display()->assertOk()->assertSee('Актуальный контекст')->assertDontSee('Устаревший контекст')->assertSee('admin-tag', false);
        $tag = AdminTag::make('Менеджер', '<script>bad()</script>', null, '"><script>');
        $this->assertStringContainsString('&lt;script&gt;', $tag);
        $this->assertStringNotContainsString('<script>', $tag);
        $this->assertStringContainsString('admin-tag--neutral', $tag);
    }

    public function test_main_filter_submission_stays_on_main_and_preserves_focus(): void
    {
        $this->actingAs($this->makeAdmin())->post(route('platform.main', ['method' => 'applyFilters']), ['filter' => ['focus' => 'unassigned', 'project_id' => 'none']])
            ->assertRedirect(route('platform.main', ['filter' => ['focus' => 'unassigned', 'project_id' => 'none']]));
    }
}
