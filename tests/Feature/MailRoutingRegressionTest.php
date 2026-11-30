<?php

namespace Tests\Feature;

use App\Domain\Classification\ClassifyAndMatchMessage;
use App\Domain\Projects\ConfirmedMailProject;
use App\Domain\Projects\ProjectMatcher;
use App\Domain\Projects\ProjectService;
use App\Domain\Projects\RevisitUnassignedMail;
use App\Enums\MessageClassification;
use App\Enums\MessageProcessingStatus;
use App\Enums\ProjectStatus;
use App\Jobs\AnalyzeMessageJob;
use App\Models\AnalysisCorrection;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Support\MailRoutingText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MailRoutingRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_common_support_alias_does_not_merge_distinct_clients(): void
    {
        Queue::fake();
        $tekta = app(ProjectService::class)->create(['name' => 'Tekta', 'status' => ProjectStatus::Active, 'keywords' => ['Текта', 'поддержка', 'ЛК клиента и брокера']]);
        $mail = Message::factory()->create(['source' => 'yandex', 'sender' => 'redmine@kelnik.pro', 'subject' => '[STAVNI Обводный и Корпоративный сайт, поддержка - Support #99597] Интеграция видео']);
        $this->assertNull(app(ProjectMatcher::class)->match($mail)->projectId);
        $result = app(ClassifyAndMatchMessage::class)->handle($mail);
        $this->assertNotSame($tekta->id, $result['message']->project_id);
        $this->assertSame('STAVNI Обводный и Корпоративный сайт', $result['message']->project->name);
    }

    public function test_confirmed_jira_and_client_domains_work_from_empty_projects(): void
    {
        Queue::fake();
        $jira = Message::factory()->create(['source' => 'yandex', 'sender' => 'jira@example.com', 'subject' => '[Jira] (GIG-123) Тестирование']);
        $result = app(ClassifyAndMatchMessage::class)->handle($jira);
        $this->assertSame('Гигаплан', $result['message']->project->name);
        $lead = Message::factory()->create(['source' => 'yandex', 'sender' => 'LK@tekta.com', 'subject' => 'Новая заявка на обратную связь']);
        $result = app(ClassifyAndMatchMessage::class)->handle($lead);
        $this->assertSame('Tekta', $result['message']->project->name);
        $this->assertSame(MessageClassification::SiteLead, $result['message']->classification);
        $this->assertSame(2, Project::count());
    }

    public function test_aspro_project_is_revisited_after_tracker_task_arrives(): void
    {
        Queue::fake();
        $mail = Message::factory()->create(['source' => 'yandex', 'sender' => 'notice@aspro.cloud', 'subject' => 'Уведомление Задача: Интеграция видео на сайте', 'body' => 'Выложено на тест', 'project_id' => null, 'classification' => MessageClassification::Technical, 'processing_status' => MessageProcessingStatus::Classified]);
        $this->assertNull(app(ProjectMatcher::class)->match($mail)->projectId);
        $project = Project::factory()->create(['name' => 'STAVNI']);
        ProjectTask::query()->create(['project_id' => $project->id, 'source' => 'redmine', 'external_key' => '51', 'title' => 'Интеграция видео', 'status' => 'open']);
        app(RevisitUnassignedMail::class)->handle();
        $this->assertSame($project->id, $mail->fresh()->project_id);
        Queue::assertPushed(AnalyzeMessageJob::class);
    }

    public function test_manual_unassignment_is_not_overwritten_by_revisit(): void
    {
        Queue::fake();
        Project::factory()->create(['name' => 'Tekta']);
        $mail = Message::factory()->create(['source' => 'yandex', 'sender' => 'LK@tekta.com', 'project_id' => null, 'classification' => MessageClassification::SiteLead, 'processing_status' => MessageProcessingStatus::NeedsManual]);
        AnalysisCorrection::query()->create(['message_id' => $mail->id, 'field' => 'project_id', 'ai_value' => null, 'manager_value' => null]);
        app(RevisitUnassignedMail::class)->handle();
        $this->assertNull($mail->fresh()->project_id);
    }

    public function test_ambiguous_aspro_work_title_does_not_guess_a_project(): void
    {
        $a = Project::factory()->create();
        $b = Project::factory()->create();
        foreach ([$a, $b] as $n => $project) {
            ProjectTask::query()->create(['project_id' => $project->id, 'source' => 'redmine', 'external_key' => (string) ($n + 1), 'title' => 'Интеграция видео', 'status' => 'open']);
        }
        $mail = Message::factory()->create(['source' => 'yandex', 'sender' => 'notice@aspro.cloud', 'subject' => 'Уведомление Задача: Интеграция видео на сайте', 'project_id' => null]);
        $this->assertNull(app(ConfirmedMailProject::class)->existing($mail));
    }

    public function test_credentials_do_not_enter_llm_routing(): void
    {
        $mail = Message::factory()->create(['source' => 'yandex', 'subject' => 'пароль APN-STAGE', 'body' => 'Confidential credential delivery']);
        $result = app(ClassifyAndMatchMessage::class)->handle($mail);
        $this->assertSame(MessageClassification::Ignored, $result['message']->classification);
        $this->assertNull($result['message']->project_id);
    }

    public function test_confirmed_identity_obeys_auto_create_switch_and_threshold(): void
    {
        $mail = Message::factory()->create(['source' => 'yandex', 'sender' => 'LK@tekta.com', 'project_id' => null]);
        $settings = \App\Models\AppSetting::current();
        $settings->update(['auto_create_projects' => false]);
        $this->assertNull(app(ConfirmedMailProject::class)->createIfConfirmed($mail, MessageClassification::SiteLead));
        $settings->update(['auto_create_projects' => true, 'auto_create_confidence_threshold' => 1.0]);
        $this->assertNull(app(ConfirmedMailProject::class)->createIfConfirmed($mail, MessageClassification::SiteLead));
        $this->assertSame(0, Project::count());
    }

    public function test_multiple_confirmed_client_domains_do_not_identify_one_project(): void
    {
        $mail = Message::factory()->create(['source' => 'yandex', 'sender' => 'other@example.com',
            'subject' => 'Сравнение сайтов', 'body' => 'https://rbi.ru/ и https://tekta.ru/']);
        $this->assertNull(app(ConfirmedMailProject::class)->identity($mail));
        $this->assertNull(app(ConfirmedMailProject::class)->createIfConfirmed($mail, MessageClassification::Client));
        $this->assertSame(0, Project::count());
    }

    public function test_compact_aspro_text_is_used_before_truncation(): void
    {
        $text = 'Аспро.Cloud'.str_repeat(" \n", 1000).'Клиент сообщил об ошибке';
        $compact = MailRoutingText::compact($text);
        $this->assertStringContainsString('Клиент сообщил об ошибке', mb_substr($compact, 0, 400));
    }
}
