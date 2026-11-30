<?php

namespace Tests\Feature;

use App\Domain\Classification\ClassifyAndMatchMessage;
use App\Domain\Projects\ConfirmedMailProject;
use App\Domain\Projects\ProjectMatcher;
use App\Domain\Projects\ProjectService;
use App\Domain\Tasks\ProjectTaskKeyExtractor;
use App\Domain\Tasks\ResolveOrCreateProjectTask;
use App\Enums\ProjectStatus;
use App\Models\Message;
use App\Models\Project;
use App\Support\MailRoutingText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MailEighthNinthBatchFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_encoded_figma_document_name_assigns_existing_aspro_project_without_changing_original(): void
    {
        $tekta = $this->tekta();
        $body = 'Макет <a href="https://www.figma.com/proto/key/'.rawurlencode('Текта---личный-кабинет-брокера').'?node-id=1">ссылка</a>';
        $mail = $this->aspro($body);
        $this->assertSame($tekta->id, app(ProjectMatcher::class)->match($mail)->projectId);
        $this->assertSame($body, $mail->fresh()->body);
    }

    public function test_foreign_host_and_query_strings_cannot_supply_figma_project_names(): void
    {
        $this->tekta();
        foreach ([
            'https://figma.com.evil.example/proto/key/'.rawurlencode('Текта'),
            'https://www.figma.com/proto/key/Generic?title='.rawurlencode('Текта'),
            'https://example.com/proto/key/'.rawurlencode('Текта'),
            'https://www.figma.com/proto/key/'.rawurlencode('Текталь'),
        ] as $url) {
            $this->assertNull(app(ProjectMatcher::class)->match($this->aspro($url))->projectId);
        }
    }

    public function test_two_figma_project_names_require_review(): void
    {
        $this->tekta();
        app(ProjectService::class)->create(['name' => 'Other Client', 'status' => ProjectStatus::Active, 'keywords' => ['БрендБ']]);
        $body = 'https://www.figma.com/design/a/'.rawurlencode('Текта-ЛК').' https://www.figma.com/design/b/'.rawurlencode('БрендБ-ЛК');
        $result = app(ProjectMatcher::class)->match($this->aspro($body));
        $this->assertNull($result->projectId);
        $this->assertTrue($result->ambiguous);
    }

    public function test_weekly_jira_digest_uses_single_space_but_not_first_ticket_as_task(): void
    {
        Queue::fake();
        $project = Project::factory()->create(['name' => 'Гигаплан']);
        $mail = $this->digest('https://kelnik.atlassian.net/browse/GIG-149?reply=1 https://kelnik.atlassian.net/browse/GIG-31');
        $result = app(ClassifyAndMatchMessage::class)->handle($mail);
        $this->assertSame($project->id, $result['message']->project_id);
        $this->assertSame('technical', $result['message']->classification->value);
        $this->assertNull(app(ProjectTaskKeyExtractor::class)->extract($mail->fresh()));
        $task = app(ResolveOrCreateProjectTask::class)->handle($mail->fresh());
        $this->assertNull($task);
    }

    public function test_mixed_or_unknown_jira_spaces_stay_unmatched(): void
    {
        foreach ([
            'https://kelnik.atlassian.net/browse/GIG-1 https://kelnik.atlassian.net/browse/SCRUM-2',
            'https://kelnik.atlassian.net/browse/GIG-1 https://kelnik.atlassian.net/browse/UNKNOWN-2',
            'https://kelnik.atlassian.net/browse/UNKNOWN-2',
        ] as $body) {
            $this->assertNull(app(ConfirmedMailProject::class)->identity($this->digest($body)));
        }
    }

    public function test_jira_sender_and_link_host_must_both_be_known_and_match(): void
    {
        $mail = $this->digest('https://kelnik.atlassian.net/browse/GIG-149');
        $mail->sender = 'jira@foreign.atlassian.net';
        $this->assertNull(app(ConfirmedMailProject::class)->identity($mail));
        $mail->sender = 'jira@kelnik.atlassian.net';
        $mail->body = 'https://foreign.atlassian.net/browse/GIG-149';
        $this->assertNull(app(ConfirmedMailProject::class)->identity($mail));
    }

    public function test_explicit_ticket_owns_the_message_even_with_links_to_another_space(): void
    {
        $mail = $this->digest('https://kelnik.atlassian.net/browse/SCRUM-182');
        $mail->subject = '[Jira] (GIG-99999) Обсуждение';
        $identity = app(ConfirmedMailProject::class)->identity($mail);
        $this->assertSame('Гигаплан', $identity['name']);
    }

    public function test_document_title_decoder_ignores_queries_and_handles_html_entities(): void
    {
        $this->assertSame('Текта ЛК', MailRoutingText::projectLinkTitles('https://figma.com/file/key/'.rawurlencode('Текта-ЛК').'?a=1&amp;b=2'));
        $this->assertSame('', MailRoutingText::projectLinkTitles('https://figma.com/?name='.rawurlencode('Текта')));
    }

    private function tekta(): Project
    {
        return app(ProjectService::class)->create(['name' => 'Tekta', 'status' => ProjectStatus::Active, 'keywords' => ['Текта']]);
    }

    private function aspro(string $body): Message
    {
        return Message::factory()->create(['source' => 'yandex', 'sender' => 'notifications@aspro.cloud', 'subject' => 'Уведомление ЛК брокера | Клиенты брокера', 'body' => $body]);
    }

    private function digest(string $body): Message
    {
        return Message::factory()->create(['source' => 'yandex', 'sender' => 'jira@kelnik.atlassian.net', 'subject' => 'Константин, вот еженедельное обновление', 'body' => $body]);
    }
}
