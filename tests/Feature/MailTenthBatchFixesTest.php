<?php

namespace Tests\Feature;

use App\Domain\Classification\ClassifyAndMatchMessage;
use App\Domain\Projects\ConfirmedMailProject;
use App\Domain\Tasks\ResolveOrCreateProjectTask;
use App\Models\Message;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MailTenthBatchFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_jira_owner_wins_over_test_site_and_is_persisted_on_the_task(): void
    {
        Queue::fake();
        $giga = Project::factory()->create(['name' => 'Гигаплан']);
        Project::factory()->create(['name' => 'STAVNI Обводный и Корпоративный сайт']);
        $mail = Message::factory()->create(['source' => 'yandex', 'sender' => 'jira@kelnik.atlassian.net',
            'subject' => '[Jira] (GIG-160) Согласие на пользовательское соглашение',
            'body' => 'Протестировано https://obvodnyj.ksdev.ru/cookie и https://obvodnyj.ksdev.ru/policy']);
        $classified = app(ClassifyAndMatchMessage::class)->handle($mail)['message'];
        $this->assertSame($giga->id, $classified->project_id);
        $task = app(ResolveOrCreateProjectTask::class)->handle($classified);
        $this->assertSame($giga->id, $task->project_id);
        $this->assertSame('GIG-160', $task->external_key);
        $next = Message::factory()->create(['source' => 'yandex', 'sender' => 'jira@kelnik.atlassian.net',
            'subject' => '[Jira] (GIG-160) Следующее обновление', 'body' => 'https://obvodnyj.ksdev.ru/policy']);
        $this->assertSame($giga->id, app(ClassifyAndMatchMessage::class)->handle($next)['message']->project_id);
    }

    public function test_single_space_digest_wins_over_referenced_client_site(): void
    {
        $mail = Message::factory()->create(['source' => 'yandex', 'sender' => 'jira@kelnik.atlassian.net',
            'subject' => 'Еженедельная сводка',
            'body' => 'https://kelnik.atlassian.net/browse/GIG-160 https://kelnik.atlassian.net/browse/GIG-31 https://obvodnyj.ksdev.ru/policy']);
        $this->assertSame('Гигаплан', app(ConfirmedMailProject::class)->identity($mail)['name']);
    }

    public function test_regular_client_mail_still_uses_its_own_site(): void
    {
        $mail = Message::factory()->create(['source' => 'yandex', 'sender' => 'client@example.com',
            'subject' => 'Правки сайта', 'body' => 'https://obvodnyj.ksdev.ru/policy']);
        $this->assertSame('STAVNI Обводный и Корпоративный сайт', app(ConfirmedMailProject::class)->identity($mail)['name']);
    }
}
