<?php

namespace Tests\Feature;

use App\Domain\Classification\MessageClassifier;
use App\Domain\Projects\AutoAssignProjectViaLlm;
use App\Domain\Tasks\ResolveOrCreateProjectTask;
use App\Enums\MessageClassification;
use App\Hermes\Contracts\LlmProvider;
use App\Hermes\ProcessIncomingMessage;
use App\Models\AppSetting;
use App\Models\Message;
use App\Models\ProjectTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

class MailMarketingRoutingTest extends TestCase
{
    use RefreshDatabase;

    public function test_aspro_marketing_with_subscription_evidence_precedes_technical_sender(): void
    {
        $mail = Message::factory()->create(['sender' => 'news@aspro.cloud', 'subject' => 'Новый отчёт о доходах',
            'body' => 'Новый продукт. Отписаться <https://news.example.test/unsubscribe/123>']);
        $this->assertSame(MessageClassification::Newsletter, app(MessageClassifier::class)->classify($mail)->classification);
        $mail->body = 'Не успел отписаться вчера вечером, обновление выложено.';
        $this->assertSame(MessageClassification::Technical, app(MessageClassifier::class)->classify($mail)->classification);
    }

    public function test_actual_task_and_weekly_ticket_digest_stay_technical_even_with_unsubscribe_link(): void
    {
        $mail = Message::factory()->create(['sender' => 'notifications@aspro.cloud', 'subject' => 'Уведомление Задача: Исправление поиска',
            'body' => 'Задача: Исправление поиска. Отписаться https://news.example.test/unsubscribe/123']);
        $this->assertSame(MessageClassification::Technical, app(MessageClassifier::class)->classify($mail)->classification);
        $mail->sender = 'jira@company.atlassian.net';
        $mail->subject = 'Еженедельное обновление';
        $mail->body = 'Упоминания по задачам: https://company.atlassian.net/browse/GIG-31 Отписаться https://news.example.test/unsubscribe/123';
        $this->assertSame(MessageClassification::Technical, app(MessageClassifier::class)->classify($mail)->classification);
    }

    public function test_other_technical_sources_keep_precedence_over_subscription_headers(): void
    {
        $mail = Message::factory()->create(['sender' => 'notifications@github.com', 'subject' => '[GitHub] Issue opened',
            'body' => 'Issue updated', 'headers' => ['List-Unsubscribe' => '<mailto:unsubscribe@example.test>']]);
        $this->assertSame(MessageClassification::Technical, app(MessageClassifier::class)->classify($mail)->classification);
    }

    public function test_marketing_pipeline_does_not_call_llm_or_create_work(): void
    {
        AppSetting::current()->update(['auto_assign_projects_llm' => true]);
        $this->mock(LlmProvider::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('completeJson');
            $mock->shouldNotReceive('analyze');
        });
        $mail = Message::factory()->create(['sender' => 'news@aspro.cloud', 'subject' => 'Осенняя акция',
            'body' => 'Консультация по скидке. Отписаться https://news.example.test/unsubscribe/123']);
        app(ProcessIncomingMessage::class)->handle($mail);
        $this->assertSame(MessageClassification::Newsletter, $mail->fresh()->classification);
        $this->assertNull($mail->fresh()->project_task_id);
        $this->assertSame(0, $mail->managerActions()->count());
        $this->assertSame(0, ProjectTask::count());
    }

    public function test_personal_mail_is_not_sent_for_project_routing(): void
    {
        AppSetting::current()->update(['auto_assign_projects_llm' => true]);
        $this->mock(LlmProvider::class, fn (MockInterface $mock) => $mock->shouldNotReceive('completeJson'));
        $mail = Message::factory()->create(['classification' => MessageClassification::Personal, 'project_id' => null]);
        $this->assertNull(app(AutoAssignProjectViaLlm::class)->tryAssign($mail));
    }

    public function test_excluded_mail_cannot_create_external_task_just_because_it_contains_a_ticket_key(): void
    {
        foreach ([MessageClassification::Newsletter, MessageClassification::Personal] as $classification) {
            $mail = Message::factory()->create(['classification' => $classification, 'subject' => '[Jira] GIG-31']);
            $this->assertNull(app(ResolveOrCreateProjectTask::class)->handle($mail));
        }
        $this->assertSame(0, ProjectTask::count());
    }
}
