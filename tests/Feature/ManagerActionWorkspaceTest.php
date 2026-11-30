<?php

namespace Tests\Feature;

use App\Enums\ManagerActionStatus;
use App\Models\Event;
use App\Models\ManagerAction;
use App\Models\Message;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ManagerActionWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function action(?string $draft = null): ManagerAction
    {
        $project = Project::factory()->create();
        $message = Message::factory()->create(['project_id' => $project->id, 'subject' => 'Контекст запроса', 'body' => '<script>unsafe()</script>']);
        $event = Event::create(['project_id' => $project->id, 'message_id' => $message->id, 'type' => 'information_only', 'summary' => 'Клиент ждёт решения по срокам']);

        return ManagerAction::create(['project_id' => $project->id, 'message_id' => $message->id, 'event_id' => $event->id,
            'action_type' => 'review', 'status' => 'pending', 'reason' => 'Нужно согласовать дату', 'draft_reply' => $draft]);
    }

    public function test_review_without_draft_prioritizes_decision_and_hides_optional_editor(): void
    {
        $action = $this->action();
        $response = $this->screen('platform.manager-actions.view', ['manager_action' => $action])->actingAs($this->makeAdmin())->display();
        $response->assertOk()->assertSeeInOrder(['Что требует вашего решения', 'Клиент ждёт решения по срокам', 'Нужно согласовать дату', 'Ваше решение', 'Принять в работу', 'Исходное сообщение', 'Служебные сведения'])
            ->assertDontSee('name="form[final_reply]"', false)->assertSee('name="form[draft_reply]"', false)
            ->assertDontSee('<script>unsafe()</script>', false)->assertSee('&lt;script&gt;', false);
    }

    public function test_edited_reply_and_notes_are_saved_on_approval_without_sending(): void
    {
        Mail::fake();
        $action = $this->action('Первый черновик');
        $this->screen('platform.manager-actions.view', ['manager_action' => $action])->actingAs($this->makeAdmin())
            ->method('approve', ['form' => ['draft_reply' => 'Уточнённый ответ', 'manager_notes' => 'Срок согласован']])->assertOk();
        $action->refresh();
        $this->assertSame(ManagerActionStatus::Approved, $action->status);
        $this->assertSame('Уточнённый ответ', $action->final_reply);
        $this->assertSame('Срок согласован', $action->manager_notes);
        $this->assertDatabaseHas('analysis_corrections', ['message_id' => $action->message_id, 'field' => 'draft_reply', 'manager_value' => 'Уточнённый ответ']);
        Mail::assertNothingSent();
    }

    public function test_clearing_editor_cannot_silently_approve_old_draft(): void
    {
        $action = $this->action('Старый ответ');
        $this->actingAs($this->makeAdmin())->postJson(route('platform.manager-actions.view', ['manager_action' => $action, 'method' => 'approve']), ['form' => ['draft_reply' => '']])
            ->assertUnprocessable()->assertJsonValidationErrors(['form.draft_reply']);
        $this->assertSame(ManagerActionStatus::Pending, $action->fresh()->status);
    }

    public function test_draft_save_can_clear_notes_and_completion_keeps_latest_text(): void
    {
        $action = $this->action('Первый ответ');
        $action->update(['manager_notes' => 'Старая заметка']);
        $admin = $this->makeAdmin();
        $this->screen('platform.manager-actions.view', ['manager_action' => $action])->actingAs($admin)->method('editDraft', ['form' => ['draft_reply' => 'Сохранённый ответ', 'manager_notes' => '']])->assertOk();
        $this->assertNull($action->fresh()->manager_notes);
        $this->screen('platform.manager-actions.view', ['manager_action' => $action])->actingAs($admin)->method('complete', ['form' => ['draft_reply' => 'Итоговый ответ', 'manager_notes' => 'Обработано вручную']])->assertOk()->assertSee('Итоговый ответ');
        $this->assertSame(ManagerActionStatus::Completed, $action->fresh()->status);
        $this->assertSame('Обработано вручную', $action->fresh()->manager_notes);
    }

    public function test_completed_action_is_read_only_and_repeated_approval_does_not_change_it(): void
    {
        $action = $this->action('Изначальный ответ');
        $action->update(['status' => 'completed', 'final_reply' => 'Принятый ответ', 'manager_notes' => 'Решение сохранено']);
        $admin = $this->makeAdmin();
        $this->screen('platform.manager-actions.view', ['manager_action' => $action])->actingAs($admin)->display()->assertOk()
            ->assertSee('Принятый ответ')->assertDontSee('name="form[draft_reply]"', false)->assertDontSee('Отклонить предложение');
        $this->screen('platform.manager-actions.view', ['manager_action' => $action])->actingAs($admin)->method('approve', ['form' => ['draft_reply' => 'Другой ответ', 'manager_notes' => 'Новая заметка']])->assertOk();
        $this->assertSame('Принятый ответ', $action->fresh()->final_reply);
        $this->assertSame('Решение сохранено', $action->fresh()->manager_notes);
    }

    public function test_reply_without_generated_draft_has_visible_editor_and_requires_text(): void
    {
        $action = $this->action();
        $action->update(['action_type' => 'reply']);
        $admin = $this->makeAdmin();
        $this->screen('platform.manager-actions.view', ['manager_action' => $action])->actingAs($admin)->display()->assertOk()
            ->assertSee('Ответ клиенту')->assertSee('Подтвердить ответ')->assertDontSee('Подготовить ответ, если нужен');
        $this->actingAs($admin)->postJson(route('platform.manager-actions.view', ['manager_action' => $action, 'method' => 'approve']), ['form' => ['draft_reply' => '']])
            ->assertUnprocessable()->assertJsonValidationErrors(['form.draft_reply']);
        $this->assertSame(ManagerActionStatus::Pending, $action->fresh()->status);
    }

    public function test_approved_completion_saves_processing_result(): void
    {
        $action = $this->action();
        $action->update(['status' => 'approved']);
        $this->screen('platform.manager-actions.view', ['manager_action' => $action])->actingAs($this->makeAdmin())->method('complete', ['form' => ['manager_notes' => 'Проверил и ответил клиенту']])->assertOk();
        $this->assertSame(ManagerActionStatus::Completed, $action->fresh()->status);
        $this->assertSame('Проверил и ответил клиенту', $action->fresh()->manager_notes);
    }
}
