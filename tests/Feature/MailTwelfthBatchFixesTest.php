<?php

namespace Tests\Feature;

use App\Domain\Classification\MessageClassifier;
use App\Domain\Projects\ConfirmedMailProject;
use App\Domain\Tasks\MailSubjectGroupKey;
use App\Domain\Tasks\ResolveOrCreateProjectTask;
use App\Hermes\Contracts\LlmProvider;
use App\Hermes\ProcessIncomingMessage;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Support\MailRoutingText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

class MailTwelfthBatchFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_site_consent_receipts_skip_work_and_llm_but_keep_originals(): void
    {
        Queue::fake();
        $this->mock(LlmProvider::class, fn (MockInterface $mock) => $mock->shouldNotReceive('completeJson'));
        foreach ([
            'Я, Тестовый Контакт тест, подтверждаю правильность внесенных мною данных.',
            'Клиент Тестовый Контакт тест ознакомился с договором оферты и подтверждает свое согласие с ним.',
        ] as $text) {
            $body = 'ЖК "ЭРА", корпус 6, № 64 '.$text;
            $mail = $this->mail('Тестовый Контакт тест, № 64', $body, 'LK@tekta.com');
            $result = app(ProcessIncomingMessage::class)->handle($mail);
            $this->assertSame('ignored', $result->message->classification->value);
            $this->assertNull($mail->fresh()->project_task_id);
            $this->assertNull($mail->fresh()->project_id);
            $this->assertSame(0, $mail->managerActions()->count());
            $this->assertSame($body, $mail->fresh()->body);
        }
    }

    public function test_real_leads_and_replies_are_not_swallowed_by_consent_rule(): void
    {
        $lead = $this->mail('Заявка на бронирование', 'Клиент дал согласие, прошу перезвонить', 'noreply@rbi.ru');
        $this->assertSame('site_lead', app(MessageClassifier::class)->classify($lead)->classification->value);
        $reply = $this->mail('Re: Тестовый Контакт тест, № 64', 'Я, Тестовый Контакт тест, подтверждаю правильность внесенных мною данных.', 'LK@tekta.com');
        $this->assertNotSame('ignored', app(MessageClassifier::class)->classify($reply)->classification->value);
    }

    public function test_planerka_confirmation_is_context_and_human_meeting_request_is_not(): void
    {
        $body = 'Запланирована новая встреча Вы и другие участники были уведомлены по электронной почте.';
        $confirmation = $this->mail('Подтверждено: Звонок 30 мин на 12:00 завтра', $body, 'push@planerka.app');
        $this->assertSame('ignored', app(MessageClassifier::class)->classify($confirmation)->classification->value);
        $human = $this->mail('Подтверждено: Звонок 30 мин на 12:00 завтра', $body, 'person@tekta.com');
        $this->assertNotSame('ignored', app(MessageClassifier::class)->classify($human)->classification->value);
    }

    public function test_cited_product_demo_does_not_own_a_legal_discussion(): void
    {
        foreach (['', '> > > '] as $quote) {
            $body = $quote.'Для ознакомления с продуктом лично по адресу https://obvodnyj.ksdev.ru/cookie '.$quote.'(доступы demo_login / demo_password)';
            $mail = $this->mail('Re[2]: Консультация по персональным данным', $body, 'lawyer@example.com');
            $this->assertNull(app(ConfirmedMailProject::class)->identity($mail));
            $this->assertStringNotContainsString('obvodnyj.ksdev.ru', MailRoutingText::projectRoutingText($body));
            $this->assertSame($body, $mail->fresh()->body);
        }
    }

    public function test_real_client_domain_and_normal_project_links_keep_their_identity(): void
    {
        $mail = $this->mail('Правки', 'Откройте https://obvodnyj.ksdev.ru/policy', 'person@example.com');
        $this->assertSame('STAVNI Обводный и Корпоративный сайт', app(ConfirmedMailProject::class)->identity($mail)['name']);
        $mail->sender = 'person@stavni-dom.ru';
        $mail->body = 'Для ознакомления с продуктом https://obvodnyj.ksdev.ru/policy (доступы demo_login / demo_password)';
        $this->assertSame('STAVNI Обводный и Корпоративный сайт', app(ConfirmedMailProject::class)->identity($mail)['name']);
    }

    public function test_counted_reply_prefix_recovers_same_work_thread(): void
    {
        $this->assertSame('Консультация по персональным данным', MailSubjectGroupKey::stripPrefixes('Re[2]: Fwd: Консультация по персональным данным'));
        $old = $this->mail('Re: Консультация по персональным данным', 'Обсудим документы', 'lawyer@example.com');
        $old->update(['classification' => 'client', 'received_at' => now()->subHours(2), 'conversation_id' => Conversation::create(['subject' => $old->subject])->id]);
        $task = app(ResolveOrCreateProjectTask::class)->handle($old->fresh());
        $new = $this->mail('Re[2]: Консультация по персональным данным', 'Пришлите файлом', 'lawyer@example.com');
        $new->update(['classification' => 'client', 'user_id' => $old->user_id, 'received_at' => now(), 'conversation_id' => Conversation::create(['subject' => $new->subject])->id]);
        $this->assertSame($task->id, app(ResolveOrCreateProjectTask::class)->handle($new->fresh())->id);
    }

    public function test_quoted_estate_uses_known_owner_without_merging_different_tasks(): void
    {
        $owner = Project::factory()->create(['name' => 'RBI']);
        $known = ProjectTask::create(['source' => 'redmine', 'external_key' => '97794', 'project_id' => $owner->id, 'title' => 'Сад Зеленогорска, минипланы', 'status' => 'open']);
        $mail = $this->mail('Уведомление Задача: Страница проекта &quot;Сад Зеленогорска&quot; Пограничная', 'Нужна страница', 'notifications@aspro.cloud');
        $this->assertSame($owner->id, app(ConfirmedMailProject::class)->existing($mail)->id);
        $mail->update(['classification' => 'technical', 'project_id' => $owner->id]);
        $task = app(ResolveOrCreateProjectTask::class)->handle($mail->fresh());
        $this->assertNotSame($known->id, $task->id);
        $this->assertSame('aspro', $task->source->value);
        $other = Project::factory()->create(['name' => 'Another site']);
        ProjectTask::create(['source' => 'redmine', 'external_key' => '97795', 'project_id' => $other->id, 'title' => 'Сад Зеленогорска, лоты', 'status' => 'open']);
        $this->assertNull(app(ConfirmedMailProject::class)->existing($mail->fresh()));
    }

    private function mail(string $subject, string $body, string $sender): Message
    {
        return Message::factory()->create(['source' => 'yandex', 'subject' => $subject, 'body' => $body, 'sender' => $sender, 'project_id' => null]);
    }
}
