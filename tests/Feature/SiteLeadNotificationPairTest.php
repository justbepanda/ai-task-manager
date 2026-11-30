<?php

namespace Tests\Feature;

use App\Domain\Tasks\MatchSiteLeadNotification;
use App\Domain\Tasks\ResolveOrCreateProjectTask;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SiteLeadNotificationPairTest extends TestCase
{
    use RefreshDatabase;

    public static function kinds(): array
    {
        return [[1], [2], [3]];
    }

    #[DataProvider('kinds')]
    public function test_complementary_notifications_share_one_task_for_each_form_kind(int $kind): void
    {
        $project = Project::factory()->create(['name' => 'RBI']);
        $raw = $this->lead($project, 'raw', $kind, now()->subSeconds(3));
        $one = app(ResolveOrCreateProjectTask::class)->handle($raw);
        $readable = $this->lead($project, 'readable', $kind, now());
        $this->assertSame($one->id, app(ResolveOrCreateProjectTask::class)->handle($readable)->id);
        $this->assertSame($raw->body, $raw->fresh()->body);
    }

    public function test_reverse_arrival_order_and_repeated_real_submission_do_not_merge_two_requests(): void
    {
        $project = Project::factory()->create(['name' => 'RBI']);
        $readable = $this->lead($project, 'readable', 1, now()->subSeconds(4));
        $one = app(ResolveOrCreateProjectTask::class)->handle($readable);
        $raw = $this->lead($project, 'raw', 1, now()->subSeconds(3));
        $this->assertSame($one->id, app(ResolveOrCreateProjectTask::class)->handle($raw)->id);
        $second = $this->lead($project, 'raw', 1, now()->subSecond());
        $two = app(ResolveOrCreateProjectTask::class)->handle($second);
        $this->assertNotSame($one->id, $two->id);
        $secondReadable = $this->lead($project, 'readable', 1, now());
        $this->assertSame($two->id, app(ResolveOrCreateProjectTask::class)->handle($secondReadable)->id);
    }

    public function test_phone_name_form_time_sender_user_and_project_are_required(): void
    {
        $project = Project::factory()->create(['name' => 'RBI']);
        $raw = $this->lead($project, 'raw', 1, now()->subSeconds(3));
        app(ResolveOrCreateProjectTask::class)->handle($raw);
        $variants = [
            ['body' => "ФИО: Анна\nТелефон: +7 (999) 222-33-44"],
            ['body' => "ФИО: Борис\nТелефон: +7 (999) 111-22-33"],
            ['subject' => 'Заявка на бронирование'],
            ['received_at' => now()->addMinutes(4)],
            ['sender' => 'noreply@another.test'],
            ['user_id' => User::factory()->create()->id],
            ['project_id' => Project::factory()->create()->id],
        ];
        foreach ($variants as $change) {
            $message = $this->lead($project, 'readable', 1, now());
            $message->update($change);
            $this->assertNull(app(MatchSiteLeadNotification::class)->match($message));
        }
    }

    public function test_delayed_complementary_delivery_still_pairs_with_the_unique_submission(): void
    {
        $project = Project::factory()->create(['name' => 'RBI']);
        $raw = $this->lead($project, 'raw', 1, now()->subSeconds(133));
        $task = app(ResolveOrCreateProjectTask::class)->handle($raw);
        $readable = $this->lead($project, 'readable', 1, now());
        $this->assertSame($task->id, app(ResolveOrCreateProjectTask::class)->handle($readable)->id);
    }

    public function test_conflicting_event_dates_and_ambiguous_raw_submissions_stay_separate(): void
    {
        $project = Project::factory()->create(['name' => 'RBI']);
        $raw = $this->lead($project, 'raw', 2, now()->subSeconds(3));
        app(ResolveOrCreateProjectTask::class)->handle($raw);
        $readable = $this->lead($project, 'readable', 2, now());
        $readable->update(['body' => str_replace('22.09.2026', '21.09.2026', $readable->body)]);
        $this->assertNull(app(MatchSiteLeadNotification::class)->match($readable));
        $another = $this->lead($project, 'raw', 2, now()->subSecond());
        app(ResolveOrCreateProjectTask::class)->handle($another);
        $ambiguous = $this->lead($project, 'readable', 2, now());
        $this->assertNull(app(MatchSiteLeadNotification::class)->match($ambiguous));
    }

    public function test_manual_corrections_and_locked_tasks_are_respected(): void
    {
        $project = Project::factory()->create(['name' => 'RBI']);
        $raw = $this->lead($project, 'raw', 1, now()->subSeconds(3));
        $task = app(ResolveOrCreateProjectTask::class)->handle($raw);
        $readable = $this->lead($project, 'readable', 1, now());
        $readable->analysisCorrections()->create(['field' => 'project_task_id', 'ai_value' => '1', 'manager_value' => null]);
        $this->assertNull(app(MatchSiteLeadNotification::class)->match($readable));
        $task->update(['workflow_locked' => true]);
        $other = $this->lead($project, 'readable', 1, now());
        $this->assertNull(app(MatchSiteLeadNotification::class)->match($other));
    }

    private function lead(Project $project, string $format, int $kind, $time): Message
    {
        $subject = match ($kind) {
            1 => $format === 'raw' ? 'Заказ обратного звонка' : 'Заявка на обратный звонок',
            2 => 'Заявка на бронирование',
            3 => 'Заявка на получение ипотеки',
        };
        $body = $format === 'raw'
            ? "40140\n00000431\n22.09.2026 12:00:00\n{$kind}\nАнна\n192.0.2.10\n+ 7 (999) 111-22-33\nnone\ndirect"
            : "ФИО: Анна\nТелефон: +7 (999) 111-22-33\n".($kind !== 1 ? "Дата создания: 22.09.2026 12:00:00\n" : '');

        return Message::factory()->create(['source' => 'yandex', 'sender' => 'noreply@rbi.ru', 'subject' => $subject,
            'body' => $kind !== 1 ? str_replace("\n", "\r\n", $body) : $body, 'received_at' => $time, 'classification' => 'site_lead', 'processing_status' => 'applied',
            'project_id' => $project->id, 'conversation_id' => Conversation::create(['subject' => $subject])->id]);
    }
}
