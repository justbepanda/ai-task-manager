<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\AI\Services\BuildMessageContext;
use App\Domain\Projects\ProjectMemoryService;
use App\Domain\Tasks\AttachMessagesToProjectTask;
use App\Domain\Tasks\GroupMessagesBySubject;
use App\Domain\Tasks\ProjectTaskService;
use App\Domain\Tasks\ResolveOrCreateProjectTask;
use App\Domain\Tasks\TaskWorkflowService;
use App\Enums\MessageClassification;
use App\Enums\ProjectMemoryKind;
use App\Enums\ProjectTaskSource;
use App\Enums\ProjectTaskStatus;
use App\Enums\TaskWorkflowStatus;
use App\Jobs\AnalyzeMessageJob;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TaskWorkflowAndGroupingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function newer_mail_reopens_a_closed_task(): void
    {
        $project = Project::factory()->create();
        $task = ProjectTask::query()->create([
            'project_id' => $project->id,
            'source' => ProjectTaskSource::Redmine,
            'external_key' => '501',
            'title' => 'Форма',
            'status' => ProjectTaskStatus::Done,
            'workflow_status' => TaskWorkflowStatus::Closed,
            'workflow_locked' => true,
            'closed_at' => now()->subDay(),
            'last_message_at' => now()->subDay(),
        ]);

        $message = Message::factory()->create([
            'project_id' => $project->id,
            'classification' => MessageClassification::Technical,
            'subject' => '[RBI - Bug #501] (Обратная связь) Клиент написал снова',
            'received_at' => now(),
            'requires_manager' => true,
        ]);

        $resolved = app(ResolveOrCreateProjectTask::class)->handle($message);

        $this->assertSame($task->id, $resolved?->id);
        $fresh = $task->fresh();
        $this->assertSame(TaskWorkflowStatus::NeedsReply, $fresh->workflow_status);
        $this->assertFalse($fresh->workflow_locked);
        $this->assertNull($fresh->closed_at);
    }

    #[Test]
    public function older_mail_does_not_reopen_a_closed_task(): void
    {
        $task = ProjectTask::query()->create([
            'source' => ProjectTaskSource::Manual,
            'external_key' => 'manual:old',
            'title' => 'Закрытая',
            'status' => ProjectTaskStatus::Done,
            'workflow_status' => TaskWorkflowStatus::Closed,
            'workflow_locked' => true,
            'closed_at' => now(),
            'last_message_at' => now(),
        ]);

        $message = Message::factory()->create([
            'classification' => MessageClassification::Client,
            'subject' => 'Старое письмо',
            'received_at' => now()->subDays(3),
        ]);

        app(TaskWorkflowService::class)->noteNewestMessage($task, $message, null, false);

        $this->assertSame(TaskWorkflowStatus::Closed, $task->fresh()->workflow_status);
    }

    #[Test]
    public function same_subject_moves_the_whole_group_onto_one_task(): void
    {
        Queue::fake();
        $project = Project::factory()->create();
        $target = ProjectTask::query()->create([
            'project_id' => $project->id,
            'source' => ProjectTaskSource::Manual,
            'external_key' => 'manual:target',
            'title' => 'Колл-трекинг',
            'status' => ProjectTaskStatus::Open,
            'workflow_status' => TaskWorkflowStatus::InProgress,
        ]);

        $first = Message::factory()->create([
            'classification' => MessageClassification::Technical,
            'subject' => 'Уведомление Задача: STAVNI — правка колл-трекинга',
        ]);
        $second = Message::factory()->create([
            'classification' => MessageClassification::Technical,
            'subject' => 'Re: Уведомление Задача: STAVNI - правка колл-трекинга',
        ]);

        $moved = app(AttachMessagesToProjectTask::class)->attach($target, [$first->id], true);

        $this->assertSame(2, $moved);
        $this->assertSame($target->id, $first->fresh()->project_task_id);
        $this->assertSame($target->id, $second->fresh()->project_task_id);
        $this->assertSame($project->id, $second->fresh()->project_id);
    }

    #[Test]
    public function technical_duplicates_without_a_tracker_id_share_one_task(): void
    {
        $subject = 'Отчёт по выгрузке сырых данных брокеров на боевой стенд';
        Message::factory()->create([
            'classification' => MessageClassification::Technical,
            'subject' => $subject,
            'project_id' => null,
        ]);
        Message::factory()->create([
            'classification' => MessageClassification::Technical,
            'subject' => 'Re: '.$subject,
        ]);

        $result = app(GroupMessagesBySubject::class)->handle();

        $this->assertSame(1, $result['groups']);
        $this->assertSame(1, ProjectTask::query()->count());
        $this->assertSame(2, ProjectTask::query()->first()?->messages()->count());
    }

    #[Test]
    public function project_memory_keeps_distinct_facts_and_context_sees_task_siblings(): void
    {
        $project = Project::factory()->create();
        $memory = app(ProjectMemoryService::class);
        $memory->add($project, ProjectMemoryKind::Person, 'Инна из РБИ — основной ЛПР', null, true);
        $again = $memory->add($project, ProjectMemoryKind::Person, 'Инна из РБИ — основной ЛПР');
        $this->assertNull($again);
        $this->assertSame(1, $project->memoryFacts()->count());

        $task = ProjectTask::query()->create([
            'project_id' => $project->id,
            'source' => ProjectTaskSource::Aspro,
            'external_key' => 'aspro:test',
            'title' => 'Правка',
            'status' => ProjectTaskStatus::Open,
            'workflow_status' => TaskWorkflowStatus::NeedsReply,
        ]);

        $older = Message::factory()->create([
            'project_id' => $project->id,
            'project_task_id' => $task->id,
            'conversation_id' => Conversation::query()->create([
                'subject' => 'одно',
                'external_thread_id' => 'a',
            ])->id,
            'classification' => MessageClassification::Technical,
            'subject' => 'Уведомление Задача: Правка',
            'ai_summary' => 'Залили на стейдж',
            'received_at' => now()->subHour(),
        ]);
        $current = Message::factory()->create([
            'project_id' => $project->id,
            'project_task_id' => $task->id,
            'conversation_id' => Conversation::query()->create([
                'subject' => 'другое',
                'external_thread_id' => 'b',
            ])->id,
            'classification' => MessageClassification::Technical,
            'subject' => 'Уведомление Задача: Правка',
            'body' => 'Проверьте, пожалуйста',
            'received_at' => now(),
        ]);

        $context = app(BuildMessageContext::class)->handle($current);
        $payload = $context->toPromptArray();

        $this->assertSame($older->id, $payload['task_messages'][0]['id']);
        $this->assertSame('Залили на стейдж', $payload['task_messages'][0]['ai_summary']);
        $this->assertSame('Инна из РБИ — основной ЛПР', $payload['project']['memory'][0]['text']);
    }

    #[Test]
    public function manual_thread_move_survives_reprocessing_and_queues_new_context(): void
    {
        Queue::fake();
        $project = Project::factory()->create();
        $task = app(ProjectTaskService::class)->createManual($project->id, 'Правильная задача', TaskWorkflowStatus::InProgress);
        $conversation = Conversation::query()->create(['subject' => 'Aspro', 'external_thread_id' => 'manual-move']);
        $first = Message::factory()->create([
            'conversation_id' => $conversation->id,
            'classification' => MessageClassification::Technical,
            'subject' => 'Уведомление Задача: Ошибочно определённая задача',
        ]);
        $second = Message::factory()->create([
            'conversation_id' => $conversation->id,
            'classification' => MessageClassification::Technical,
            'subject' => 'Другая тема в той же переписке',
        ]);
        $moved = app(AttachMessagesToProjectTask::class)->attach($task, [$first->id], wholeConversation: true);
        $this->assertSame(2, $moved);
        $this->assertSame($task->id, $second->fresh()->project_task_id);
        $this->assertSame($task->id, app(ResolveOrCreateProjectTask::class)->handle($first->fresh())->id);
        app(GroupMessagesBySubject::class)->handle();
        $this->assertSame($task->id, $first->fresh()->project_task_id);
        Queue::assertPushed(AnalyzeMessageJob::class, fn ($job) => $job->refresh);
    }

    #[Test]
    public function late_old_message_and_analysis_do_not_overwrite_newer_task_state(): void
    {
        $project = Project::factory()->create();
        $latest = Message::factory()->create([
            'project_id' => $project->id,
            'classification' => MessageClassification::Technical,
            'subject' => '[RBI - Bug #888] (В работе) Актуальное название',
            'received_at' => now(),
        ]);
        $resolver = app(ResolveOrCreateProjectTask::class);
        $task = $resolver->handle($latest);
        $old = Message::factory()->create([
            'project_id' => $project->id,
            'classification' => MessageClassification::Technical,
            'subject' => '[RBI - Bug #888] (Закрыта) Устаревшее название',
            'received_at' => now()->subDay(),
        ]);
        $resolver->handle($old);
        app(TaskWorkflowService::class)->applyFromAnalysis($old->fresh(), ['task_workflow' => 'closed']);
        $fresh = $task->fresh();
        $this->assertSame('Актуальное название', $fresh->title);
        $this->assertTrue($fresh->last_message_at->equalTo($latest->received_at));
        $this->assertSame(TaskWorkflowStatus::InProgress, $fresh->workflow_status);
    }

    #[Test]
    public function new_comment_reopens_task_even_when_tracker_still_says_closed(): void
    {
        $project = Project::factory()->create();
        $task = ProjectTask::query()->create([
            'project_id' => $project->id,
            'source' => ProjectTaskSource::Redmine,
            'external_key' => '889',
            'status' => ProjectTaskStatus::Done,
            'workflow_status' => TaskWorkflowStatus::Closed,
            'workflow_locked' => true,
            'closed_at' => now()->subDay(),
            'last_message_at' => now()->subDay(),
        ]);
        $message = Message::factory()->create([
            'project_id' => $project->id,
            'classification' => MessageClassification::Technical,
            'subject' => '[RBI - Bug #889] (Закрыта) Новый комментарий',
            'received_at' => now(),
        ]);
        app(ResolveOrCreateProjectTask::class)->handle($message);
        $this->assertNotSame(TaskWorkflowStatus::Closed, $task->fresh()->workflow_status);
        $this->assertNull($task->fresh()->closed_at);
        $this->assertSame(ProjectTaskStatus::Done, $task->fresh()->status);
    }
}
