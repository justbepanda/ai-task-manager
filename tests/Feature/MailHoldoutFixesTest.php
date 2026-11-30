<?php

namespace Tests\Feature;

use App\Domain\Classification\MessageClassifier;
use App\Domain\Mail\ResetMailProjectAssignments;
use App\Domain\Projects\ProjectMatcher;
use App\Domain\Tasks\ProjectTaskKeyExtractor;
use App\Domain\Tasks\ResolveOrCreateProjectTask;
use App\Domain\Triage\AssignMessageChain;
use App\Enums\MessageClassification;
use App\Models\Conversation;
use App\Models\MailFilterSetting;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MailHoldoutFixesTest extends TestCase
{
    use RefreshDatabase;

    public static function forms(): array
    {
        return [
            ['Заявка на получение ипотеки', 'Новая заявка'],
            ['Заявка на мероприятие', 'ФИО: Тестовый клиент Телефон: +7 999 123-45-67'],
            ['Объекты: Визионер/Коллекционер', 'ФИО: Тестовый клиент<br>Телефон: +7 999 123-45-67'],
            ['Объекты: Визионер/Коллекционер', '40408 18.10.2026 17:30:12 Тестовый клиент + 7 999 123-45-67'],
        ];
    }

    #[DataProvider('forms')]
    public function test_real_forms_precede_noreply_blacklist(string $subject, string $body): void
    {
        MailFilterSetting::current()->update(['blocked_emails' => ['noreply@']]);
        $mail = Message::factory()->create(['sender' => 'noreply@rbi.ru', 'subject' => $subject, 'body' => $body]);
        $this->assertSame(MessageClassification::SiteLead, app(MessageClassifier::class)->classify($mail)->classification);
        $mail->sender = 'noreply@untrusted.test';
        $this->assertSame(MessageClassification::Ignored, app(MessageClassifier::class)->classify($mail)->classification);
    }

    public function test_object_subject_without_contact_data_is_not_a_form(): void
    {
        MailFilterSetting::current()->update(['blocked_emails' => ['noreply@']]);
        $mail = Message::factory()->create(['sender' => 'noreply@rbi.ru', 'subject' => 'Объекты: отчёт', 'body' => 'Технический отчёт']);
        $this->assertSame(MessageClassification::Ignored, app(MessageClassifier::class)->classify($mail)->classification);
    }

    public function test_normal_reply_verb_is_not_newsletter_but_subscription_link_is(): void
    {
        $mail = Message::factory()->create(['sender' => 'client@example.test', 'subject' => 'Re: Обновление условий труда',
            'body' => "Исправление проверено, всё хорошо.\nFrom: Менеджер\nSent: Wednesday\nНе успел отписаться вчера вечером, обновили ссылку."]);
        $this->assertNotSame(MessageClassification::Newsletter, app(MessageClassifier::class)->classify($mail)->classification);
        $mail->body = 'Не успел отписаться вчера вечером, всё готово.';
        $this->assertNotSame(MessageClassification::Newsletter, app(MessageClassifier::class)->classify($mail)->classification);
        $mail->body = 'Новости сервиса. Отписаться https://newsletter.example.test/unsubscribe/123';
        $this->assertSame(MessageClassification::Newsletter, app(MessageClassifier::class)->classify($mail)->classification);
        $mail->body = 'Пересланные новости. Отписаться <https://newsletter.example.test/unsubscribe/123>';
        $this->assertSame(MessageClassification::Newsletter, app(MessageClassifier::class)->classify($mail)->classification);
        $mail->body = '<p>Новости</p><a href="https://newsletter.example.test/unsubscribe/123">Отписаться</a>';
        $this->assertSame(MessageClassification::Newsletter, app(MessageClassifier::class)->classify($mail)->classification);
    }

    public function test_product_digest_with_subscription_evidence_precedes_technical_sender(): void
    {
        $mail = Message::factory()->create(['sender' => 'notice@aspro.cloud', 'subject' => 'Дайджест обновлений', 'body' => 'Новые функции. Отписаться <https://newsletter.example.test/unsubscribe/123>']);
        $this->assertSame(MessageClassification::Newsletter, app(MessageClassifier::class)->classify($mail)->classification);
        $mail->subject = 'Уведомление Задача: Обновление функциональности';
        $this->assertSame(MessageClassification::Technical, app(MessageClassifier::class)->classify($mail)->classification);
    }

    public function test_auto_reply_is_context_without_manual_analysis(): void
    {
        $mail = Message::factory()->create(['subject' => 'Automatic reply: Технические вопросы', 'body' => 'Я в отпуске', 'headers' => ['Auto-Submitted' => 'auto-replied']]);
        $this->assertSame(MessageClassification::Ignored, app(MessageClassifier::class)->classify($mail)->classification);
    }

    public function test_missing_reply_headers_share_one_task_and_one_triage_chain(): void
    {
        $first = $this->email('Помощь с испанским сайтом', 'client@example.test', now()->subDay());
        $a = app(ResolveOrCreateProjectTask::class)->handle($first);
        $reply = $this->email('Re: Помощь с испанским сайтом', 'client@example.test', now());
        $b = app(ResolveOrCreateProjectTask::class)->handle($reply);
        $this->assertSame($a->id, $b->id);
        $this->assertSame(app(AssignMessageChain::class)->key($first->fresh()), app(AssignMessageChain::class)->key($reply->fresh()));
        $this->assertSame(2, $a->messages()->count());
    }

    public function test_common_manager_different_clients_do_not_merge(): void
    {
        $first = $this->email('Технические вопросы по релизу', 'one@example.test', now()->subDay());
        $a = app(ResolveOrCreateProjectTask::class)->handle($first);
        $reply = $this->email('Re: Технические вопросы по релизу', 'two@example.test', now());
        $b = app(ResolveOrCreateProjectTask::class)->handle($reply);
        $this->assertNotSame($a->id, $b->id);
    }

    public function test_old_threads_and_conflicting_projects_do_not_merge(): void
    {
        $first = $this->email('Технические вопросы по релизу', 'client@example.test', now()->subDays(40));
        $a = app(ResolveOrCreateProjectTask::class)->handle($first);
        $reply = $this->email('Re: Технические вопросы по релизу', 'client@example.test', now());
        $b = app(ResolveOrCreateProjectTask::class)->handle($reply);
        $this->assertNotSame($a->id, $b->id);
        $p = Project::factory()->create();
        $q = Project::factory()->create();
        $reply->update(['project_id' => $p->id]);
        $b->update(['project_id' => $p->id]);
        $conflict = $this->email('Re: Технические вопросы по релизу', 'client@example.test', now()->addHour());
        $conflict->update(['project_id' => $q->id]);
        $this->assertNotSame($b->id, app(ResolveOrCreateProjectTask::class)->handle($conflict)->id);
    }

    public function test_selected_reset_keeps_other_mail_projects_and_manual_tasks(): void
    {
        $project = Project::factory()->create();
        $selected = $this->email('Исправление тестового сайта', 'client@example.test', now()->subDay());
        $selected->update(['project_id' => $project->id]);
        $task = app(ResolveOrCreateProjectTask::class)->handle($selected);
        $outside = Message::factory()->create(['project_id' => $project->id, 'body' => 'Сохранить исходное письмо']);
        $manual = ProjectTask::create(['source' => 'manual', 'external_key' => 'manual:test', 'title' => 'Ручная задача', 'status' => 'open']);
        $service = app(ResetMailProjectAssignments::class);
        $before = $service->contentDigest();
        $service->resetSelected([$selected->id]);
        $this->assertSame($before, $service->contentDigest());
        $this->assertNull($selected->fresh()->project_id);
        $this->assertNull($selected->fresh()->classification);
        $this->assertSame($project->id, $outside->fresh()->project_id);
        $this->assertFalse(ProjectTask::whereKey($task->id)->exists());
        $this->assertTrue(ProjectTask::whereKey($manual->id)->exists());
        $this->assertTrue(Project::whereKey($project->id)->exists());
    }

    public function test_selected_reset_refuses_to_remove_manager_decisions(): void
    {
        $message = Message::factory()->create();
        $message->managerActions()->create(['action_type' => 'review', 'status' => 'approved', 'reason' => 'Менеджер подтвердил']);
        try {
            app(ResetMailProjectAssignments::class)->resetSelected([$message->id]);
            $this->fail('Approved action must prevent reset');
        } catch (\RuntimeException) {
            $this->assertDatabaseHas('manager_actions', ['message_id' => $message->id, 'status' => 'approved']);
        }
    }

    public function test_empty_redmine_subject_uses_trusted_body_id_and_existing_project(): void
    {
        $project = Project::factory()->create(['name' => 'Виджет 2.0']);
        $task = ProjectTask::create(['source' => 'redmine', 'external_key' => '96551', 'project_id' => $project->id, 'title' => 'Верстка виджета', 'status' => 'open']);
        $mail = Message::factory()->create(['sender' => 'redmine@kelnik.pro', 'subject' => null,
            'classification' => MessageClassification::Technical,
            'body' => "Задача #96551 обновлена.\nFeature #96551: Верстка виджета\nhttps://redmine.kelnik.pro/issues/96551#change-1\n* Статус: Новая"]);
        $this->assertSame($project->id, app(ProjectMatcher::class)->match($mail)->projectId);
        $this->assertSame($task->id, app(ResolveOrCreateProjectTask::class)->handle($mail)->id);
        $this->assertSame($project->id, $mail->fresh()->project_id);
        $mail->sender = null;
        $mail->body = "Задача #96551 была обновлена.\nFeature #96551: Верстка виджета\nhttps://redmine.kelnik.pro/issues/96551#change-1";
        $this->assertSame('96551', app(ProjectTaskKeyExtractor::class)->extract($mail)['external_key']);
        $this->assertSame(MessageClassification::Technical, app(MessageClassifier::class)->classify($mail)->classification);
        $mail->body = str_replace('redmine.kelnik.pro', 'untrusted.example.test', $mail->body);
        $this->assertNull(app(ProjectTaskKeyExtractor::class)->extract($mail));
        $mail->body = str_replace('untrusted.example.test', 'redmine.kelnik.pro', $mail->body);
        $mail->sender = 'other@example.test';
        $this->assertNull(app(ProjectTaskKeyExtractor::class)->extract($mail));
        $mail->sender = 'redmine@kelnik.pro';
        $mail->body = 'Feature #96551: Произвольный текст без ссылки на тикет';
        $this->assertNull(app(ProjectTaskKeyExtractor::class)->extract($mail));
    }

    public function test_internal_forward_and_customer_reply_share_the_original_participant(): void
    {
        $forward = $this->email('Fwd: Обновление условий труда на сайте', 'manager@kelnik.ru', now()->subDay());
        $forward->update(['recipients' => ['colleague@kelnik.ru'], 'body' => "-------- Пересылаемое сообщение --------\n15.10.2026, 12:14, Клиент (client@example.test):\nКому: manager@kelnik.ru\nТема: Обновление условий труда на сайте;\nПросьба обновить файл"]);
        $a = app(ResolveOrCreateProjectTask::class)->handle($forward);
        $reply = $this->email('Re: Обновление условий труда на сайте', 'client@example.test', now());
        $this->assertSame($a->id, app(ResolveOrCreateProjectTask::class)->handle($reply)->id);
    }

    public function test_late_import_of_older_reply_reuses_known_newer_discussion(): void
    {
        $known = $this->email('Re: Обновление условий труда на сайте', 'client@example.test', now());
        $a = app(ResolveOrCreateProjectTask::class)->handle($known);
        $older = $this->email('Re: Обновление условий труда на сайте', 'client@example.test', now()->subDays(5));
        $this->assertSame($a->id, app(ResolveOrCreateProjectTask::class)->handle($older)->id);
    }

    private function email(string $subject, string $sender, $date): Message
    {
        $conversation = Conversation::create(['source' => 'yandex', 'external_thread_id' => fake()->uuid(), 'subject' => $subject]);

        return Message::factory()->create(['source' => 'yandex', 'sender' => $sender, 'recipients' => ['manager@kelnik.ru'],
            'conversation_id' => $conversation->id, 'subject' => $subject, 'classification' => MessageClassification::Client, 'received_at' => $date]);
    }
}
