<?php

namespace Tests\Feature;

use App\Domain\Mail\ResetMailProjectAssignments;
use App\Enums\MailSource;
use App\Enums\MessageClassification;
use App\Models\MailFilterSetting;
use App\Models\Message;
use App\Models\MessageRaw;
use App\Models\Project;
use App\Models\ProjectTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class MailReplayResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_preserves_all_original_content_and_clears_project_assignments(): void
    {
        $project = Project::factory()->create();
        $task = ProjectTask::query()->create(['project_id' => $project->id, 'source' => 'redmine', 'external_key' => '77', 'title' => 'Задача', 'status' => 'open']);
        $mail = Message::factory()->create(['source' => MailSource::Yandex, 'project_id' => $project->id, 'project_task_id' => $task->id, 'body' => 'Исходное письмо', 'metadata' => ['imap_uid' => 77, 'project_match' => ['project_id' => $project->id]]]);
        MessageRaw::query()->create(['message_id' => $mail->id, 'raw_body' => 'Original raw MIME']);
        $telegram = Message::factory()->create(['source' => MailSource::Telegram, 'body' => 'Telegram сохраняется']);
        $service = app(ResetMailProjectAssignments::class);
        $digest = $service->contentDigest();
        $service->reset();
        $this->assertSame($digest, $service->contentDigest());
        $this->assertSame(2, Message::query()->count());
        $this->assertSame(0, Project::query()->count());
        $this->assertNull($mail->fresh()->project_id);
        $this->assertNull($mail->fresh()->project_task_id);
        $this->assertSame(77, $mail->fresh()->metadata['imap_uid']);
        $this->assertArrayNotHasKey('project_match', $mail->fresh()->metadata);
        $this->assertSame('Telegram сохраняется', $telegram->fresh()->body);
        $this->assertDatabaseHas('message_raws', ['message_id' => $mail->id, 'raw_body' => 'Original raw MIME']);
    }

    public function test_replay_limits_arrivals_and_preserves_unselected_mail(): void
    {
        $settings = MailFilterSetting::current();
        $settings->update(['blocked_emails' => ['robot@example.test']]);
        $old = Message::factory()->create(['source' => MailSource::Yandex, 'sender' => 'robot@example.test', 'received_at' => now()->subDays(3)]);
        $a = Message::factory()->create(['source' => MailSource::Yandex, 'sender' => 'robot@example.test', 'received_at' => now()->subDays(2)]);
        $b = Message::factory()->create(['source' => MailSource::Yandex, 'sender' => 'robot@example.test', 'received_at' => now()->subDay()]);
        $backup = tempnam(sys_get_temp_dir(), 'mail-replay-test-');
        file_put_contents($backup, 'Test database backup placeholder');
        $run = 'test-'.bin2hex(random_bytes(6));
        $dir = storage_path('app/private/mail-replays/'.$run);
        try {
            $this->artisan('mail:replay-quality', ['--limit' => 2, '--reset-projects' => true, '--backup' => $backup, '--run' => $run])->assertSuccessful();
            $manifest = json_decode(file_get_contents($dir.'/manifest.json'), true);
            $this->assertSame([$a->id, $b->id], $manifest['message_ids']);
            $this->assertTrue($manifest['original_content_preserved']);
            $this->assertSame(3, Message::query()->count());
            $this->assertNull($old->fresh()->classification);
            $this->assertSame(MessageClassification::Ignored, $a->fresh()->classification);
        } finally {
            File::deleteDirectory($dir);
            unlink($backup);
        }
    }

    public function test_replay_offset_selects_next_mail_without_resetting_projects(): void
    {
        MailFilterSetting::current()->update(['blocked_emails' => ['robot@example.test']]);
        $project = Project::factory()->create();
        $older = Message::factory()->create(['source' => MailSource::Yandex, 'sender' => 'robot@example.test', 'received_at' => now()->subDays(2)]);
        $latest = Message::factory()->create(['source' => MailSource::Yandex, 'sender' => 'robot@example.test', 'received_at' => now()->subDay()]);
        $run = 'test-offset-'.bin2hex(random_bytes(6));
        $dir = storage_path('app/private/mail-replays/'.$run);
        try {
            $this->artisan('mail:replay-quality', ['--limit' => 1, '--offset' => 1, '--run' => $run])->assertSuccessful();
            $manifest = json_decode(file_get_contents($dir.'/manifest.json'), true);
            $this->assertSame([$older->id], $manifest['message_ids']);
            $this->assertTrue($manifest['original_content_preserved']);
            $this->assertTrue(Project::whereKey($project->id)->exists());
            $this->assertNull($latest->fresh()->classification);
            $this->assertSame(MessageClassification::Ignored, $older->fresh()->classification);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_warm_replay_keeps_processed_context_but_hides_pending_future_mail(): void
    {
        MailFilterSetting::current()->update(['blocked_emails' => ['robot@example.test']]);
        $known = Message::factory()->create(['source' => MailSource::Yandex, 'sender' => 'robot@example.test', 'received_at' => now(), 'classification' => MessageClassification::Ignored, 'processing_status' => 'classified']);
        $pending = Message::factory()->create(['source' => MailSource::Yandex, 'sender' => 'robot@example.test', 'received_at' => now()->subDay()]);
        $selected = Message::factory()->create(['source' => MailSource::Yandex, 'sender' => 'robot@example.test', 'received_at' => now()->subDays(2)]);
        $run = 'test-context-'.bin2hex(random_bytes(6));
        $dir = storage_path('app/private/mail-replays/'.$run);
        try {
            $this->artisan('mail:replay-quality', ['--limit' => 1, '--offset' => 2, '--run' => $run])->assertSuccessful();
            $manifest = json_decode(file_get_contents($dir.'/manifest.json'), true);
            $this->assertSame([$known->id], $manifest['initial_context_message_ids']);
            $this->assertSame([$selected->id], $manifest['message_ids']);
            $this->assertNull($pending->fresh()->classification);
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
