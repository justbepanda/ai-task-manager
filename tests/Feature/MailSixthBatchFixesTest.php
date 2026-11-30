<?php

namespace Tests\Feature;

use App\Domain\Classification\ClassifyAndMatchMessage;
use App\Domain\Events\ApplyProjectEventService;
use App\Domain\ManagerActions\SupersedeStaleConversationManagerActions;
use App\Domain\Projects\ConfirmedMailProject;
use App\Domain\Projects\RevisitUnassignedMail;
use App\Domain\Tasks\ResolveOrCreateProjectTask;
use App\Enums\ManagerActionStatus;
use App\Models\AppSetting;
use App\Models\Conversation;
use App\Models\Event;
use App\Models\ManagerAction;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MailSixthBatchFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_known_scrum_space_creates_its_project_and_backfills_same_ticket(): void
    {
        Queue::fake();
        AppSetting::current()->update(['auto_create_projects' => true, 'auto_create_confidence_threshold' => 0.90]);
        Project::factory()->create(['name' => 'Гигаплан']);
        $task = ProjectTask::create(['source' => 'jira', 'external_key' => 'SCRUM-182', 'title' => 'Гигачат | CDN', 'status' => 'open']);
        $known = Message::factory()->create(['sender' => 'jira@kelnik.atlassian.net', 'subject' => '[Jira] SCRUM-182',
            'project_id' => null, 'project_task_id' => $task->id, 'classification' => 'technical', 'processing_status' => 'needs_manual']);
        $mail = Message::factory()->create(['sender' => 'jira@kelnik.atlassian.net', 'subject' => 'Re: [JIRA] Назначена задача SCRUM-182',
            'body' => 'Планоплан.квартира https://kelnik.atlassian.net/browse/SCRUM']);
        $result = app(ClassifyAndMatchMessage::class)->handle($mail);
        $this->assertSame('Планоплан.квартира', $result['message']->project->name);
        app(ResolveOrCreateProjectTask::class)->handle($mail->fresh());
        app(RevisitUnassignedMail::class)->handle();
        $this->assertSame($mail->fresh()->project_id, $known->fresh()->project_id);
        $this->assertSame($task->id, $mail->fresh()->project_task_id);
        $mail->sender = 'jira@other.atlassian.net';
        $mail->body = 'https://other.atlassian.net/browse/SCRUM';
        $this->assertNull(app(ConfirmedMailProject::class)->identity($mail));
    }

    public function test_newest_pending_action_wins_across_conversations_of_one_task(): void
    {
        $task = $this->task('GIG-31');
        $old = $this->action($task, Conversation::create(['subject' => 'Mention']), now()->subDays(2));
        $new = $this->action($task, Conversation::create(['subject' => 'Update']), now()->subDay());
        $this->assertSame(1, app(SupersedeStaleConversationManagerActions::class)->afterCreated($new));
        $this->assertSame(ManagerActionStatus::Completed, $old->fresh()->status);
        $this->assertSame(ManagerActionStatus::Pending, $new->fresh()->status);
    }

    public function test_cleanup_groups_by_task_and_preserves_explicit_task_split(): void
    {
        $a = $this->task('GIG-31');
        $b = $this->task('GIG-32');
        $conversation = Conversation::create(['subject' => 'Combined thread']);
        $old = $this->action($a, $conversation, now()->subDays(3));
        $new = $this->action($a, Conversation::create(['subject' => 'Other RFC thread']), now()->subDay());
        $other = $this->action($b, $conversation, now()->subDays(2));
        $result = app(SupersedeStaleConversationManagerActions::class)->cleanupAll();
        $this->assertSame(1, $result['superseded']);
        $this->assertSame(ManagerActionStatus::Completed, $old->fresh()->status);
        $this->assertSame(ManagerActionStatus::Pending, $new->fresh()->status);
        $this->assertSame(ManagerActionStatus::Pending, $other->fresh()->status);
    }

    public function test_pure_update_also_consolidates_legacy_duplicates_without_creating_an_action(): void
    {
        $task = $this->task('GIG-31');
        $old = $this->action($task, Conversation::create(['subject' => 'First']), now()->subDays(3));
        $new = $this->action($task, Conversation::create(['subject' => 'Second']), now()->subDays(2));
        $mail = Message::factory()->create(['project_id' => $task->project_id, 'project_task_id' => $task->id,
            'classification' => 'technical', 'processing_status' => 'analyzed', 'requires_manager' => false]);
        $event = Event::create(['message_id' => $mail->id, 'project_id' => $task->project_id, 'type' => 'task_updated',
            'summary' => 'Информационное обновление', 'confidence' => 0.99, 'payload' => ['requires_manager' => false, 'suggested_action' => 'no_action']]);
        app(ApplyProjectEventService::class)->handle($event);
        $this->assertSame(ManagerActionStatus::Completed, $old->fresh()->status);
        $this->assertSame(ManagerActionStatus::Pending, $new->fresh()->status);
        $this->assertSame(2, ManagerAction::count());
    }

    public function test_late_import_cannot_replace_newer_pending_action(): void
    {
        $task = $this->task('GIG-31');
        $new = $this->action($task, Conversation::create(['subject' => 'New']), now());
        $old = $this->action($task, Conversation::create(['subject' => 'Imported old']), now()->subDays(5));
        app(SupersedeStaleConversationManagerActions::class)->afterCreated($old);
        $this->assertSame(ManagerActionStatus::Pending, $new->fresh()->status);
        $this->assertSame(ManagerActionStatus::Completed, $old->fresh()->status);
    }

    private function task(string $key): ProjectTask
    {
        return ProjectTask::create(['source' => 'jira', 'external_key' => $key, 'project_id' => Project::factory()->create()->id,
            'title' => 'Согласование', 'status' => 'open', 'workflow_status' => 'needs_reply']);
    }

    private function action(ProjectTask $task, Conversation $conversation, $date): ManagerAction
    {
        $mail = Message::factory()->create(['project_id' => $task->project_id, 'project_task_id' => $task->id,
            'conversation_id' => $conversation->id, 'classification' => 'technical', 'processing_status' => 'applied', 'requires_manager' => true, 'received_at' => $date]);

        return ManagerAction::create(['project_id' => $task->project_id, 'message_id' => $mail->id,
            'action_type' => 'review', 'status' => 'pending', 'reason' => 'Нужно согласование']);
    }
}
