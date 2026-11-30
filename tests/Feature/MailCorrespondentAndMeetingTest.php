<?php

namespace Tests\Feature;

use App\Domain\Projects\ProjectMatcher;
use App\Domain\Tasks\ResolveOrCreateProjectTask;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MailCorrespondentAndMeetingTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_topic_uses_unique_independently_confirmed_correspondent_history(): void
    {
        $project = Project::factory()->create(['name' => 'PEAK (Андорра)']);
        $old = $this->history($project, 'customer@client.test', 'https://peak.ad/about');
        $incoming = $this->incoming($old);
        $result = app(ProjectMatcher::class)->match($incoming);
        $this->assertSame($project->id, $result->projectId);
        $this->assertContains('confirmed_correspondent_history', $result->reasons);
    }

    public function test_correspondent_with_multiple_projects_stays_ambiguous(): void
    {
        $one = Project::factory()->create(['name' => 'PEAK (Андорра)']);
        $two = Project::factory()->create(['name' => 'Tekta']);
        $old = $this->history($one, 'customer@client.test', 'https://peak.ad');
        $this->history($two, 'customer@client.test', 'https://tekta.ru', $old->user_id);
        $this->assertNull(app(ProjectMatcher::class)->match($this->incoming($old))->projectId);
    }

    public function test_internal_people_and_unconfirmed_guesses_are_not_contact_memory(): void
    {
        $project = Project::factory()->create(['name' => 'PEAK (Андорра)']);
        $old = $this->history($project, 'person@kelnik.ru', 'https://peak.ad');
        $this->assertNull(app(ProjectMatcher::class)->match($this->incoming($old))->projectId);
        $unconfirmed = $this->history($project, 'other@client.test', 'Просто комментарий');
        $this->assertNull(app(ProjectMatcher::class)->match($this->incoming($unconfirmed))->projectId);
    }

    public function test_current_project_evidence_has_priority_and_threshold_is_respected(): void
    {
        $peak = Project::factory()->create(['name' => 'PEAK (Андорра)']);
        $rbi = Project::factory()->create(['name' => 'RBI']);
        $old = $this->history($peak, 'customer@client.test', 'https://peak.ad');
        $incoming = $this->incoming($old);
        $incoming->body = 'Правки https://rbi.ru/site';
        $this->assertSame($rbi->id, app(ProjectMatcher::class)->match($incoming)->projectId);
        config(['classification.project_match_auto_threshold' => 0.95]);
        $this->assertNull(app(ProjectMatcher::class)->match($this->incoming($old))->projectId);
    }

    public function test_meeting_transport_updates_share_task_but_room_reuse_next_day_does_not(): void
    {
        $old = $this->meeting(now()->subMinutes(4));
        $task = app(ResolveOrCreateProjectTask::class)->handle($old);
        $old->update(['classification' => 'technical']);
        $update = $this->meeting(now(), $old->user_id);
        $this->assertSame($task->id, app(ResolveOrCreateProjectTask::class)->handle($update)->id);
        $nextDay = $this->meeting(now()->addDay(), $old->user_id);
        $this->assertNotSame($task->id, app(ResolveOrCreateProjectTask::class)->handle($nextDay)->id);
    }

    public function test_real_request_with_same_meeting_subject_remains_a_separate_task(): void
    {
        $old = $this->meeting(now()->subMinutes(4));
        $task = app(ResolveOrCreateProjectTask::class)->handle($old);
        $request = $this->meeting(now(), $old->user_id);
        $request->update(['body' => 'Нужно отдельно согласовать документы. '.$request->body]);
        $this->assertNotSame($task->id, app(ResolveOrCreateProjectTask::class)->handle($request)->id);
    }

    private function history(Project $project, string $sender, string $body, ?int $userId = null): Message
    {
        $first = Message::factory()->create(['source' => 'yandex', 'sender' => $sender, 'subject' => 'Другая подтверждённая тема', 'body' => $body,
            'project_id' => $project->id, 'classification' => 'client', 'processing_status' => 'applied',
            'conversation_id' => Conversation::create(['subject' => 'Тема один'])->id] + ($userId !== null ? ['user_id' => $userId] : []));
        Message::factory()->create(['source' => 'yandex', 'sender' => $sender, 'subject' => 'Ещё одна подтверждённая тема', 'body' => $body,
            'project_id' => $project->id, 'classification' => 'client', 'processing_status' => 'applied', 'user_id' => $first->user_id,
            'conversation_id' => Conversation::create(['subject' => 'Тема два'])->id]);

        return $first;
    }

    private function incoming(Message $old): Message
    {
        return Message::factory()->create(['source' => 'yandex', 'sender' => $old->sender, 'user_id' => $old->user_id,
            'subject' => 'Re: Новый вопрос по срокам', 'body' => 'Подскажите сроки, пожалуйста.', 'classification' => null, 'project_id' => null]);
    }

    private function meeting($time, ?int $userId = null): Message
    {
        return Message::factory()->create(['source' => 'yandex', 'sender' => 'customer@client.test',
            'subject' => 'Звонок 30 мин между Клиентом и Менеджером',
            'body' => '; Видеоконференция: https://telemost.360.yandex.ru/j/1234567890',
            'classification' => 'client', 'received_at' => $time, 'project_id' => null,
            'conversation_id' => Conversation::create(['subject' => 'Календарная запись'])->id] + ($userId !== null ? ['user_id' => $userId] : []));
    }
}
