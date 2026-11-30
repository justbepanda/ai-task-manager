<?php

namespace Tests\Feature;

use App\Domain\Projects\ProjectMatcher;
use App\Domain\Tasks\MatchAsproChatDiscussion;
use App\Domain\Tasks\ResolveOrCreateProjectTask;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MailAsproChatContinuationTest extends TestCase
{
    use RefreshDatabase;

    public function test_short_followups_and_attachment_placeholder_share_explicitly_identified_anchor_task(): void
    {
        $rbi = Project::factory()->create(['name' => 'RBI']);
        $anchor = $this->chat('Проблема со сроком сдачи https://struny.rbi.ru/progress/', now()->subMinute(), $rbi->id);
        $task = app(ResolveOrCreateProjectTask::class)->handle($anchor);
        $this->assertNotNull($task);
        foreach (['', 'Правильно так', 'Поможете исправить?'] as $text) {
            $followup = $this->chat($text, now(), null, $anchor->user_id);
            $match = app(ProjectMatcher::class)->match($followup);
            $this->assertSame($rbi->id, $match->projectId);
            $followup->update(['project_id' => $match->projectId]);
            $this->assertSame($task->id, app(ResolveOrCreateProjectTask::class)->handle($followup)->id);
        }
    }

    public function test_window_does_not_extend_through_inferred_followups_and_other_authors_or_tenants_stay_separate(): void
    {
        $rbi = Project::factory()->create(['name' => 'RBI']);
        $anchor = $this->chat('Вопрос https://struny.rbi.ru/progress/', now()->subMinutes(4), $rbi->id);
        $task = app(ResolveOrCreateProjectTask::class)->handle($anchor);
        $middle = $this->chat('Спасибо!', now()->subMinutes(2), $rbi->id, $anchor->user_id);
        $middle->update(['project_task_id' => $task->id]);
        $late = $this->chat('Еще уточню', now(), null, $anchor->user_id);
        $this->assertNull(app(MatchAsproChatDiscussion::class)->match($late));
        foreach (['other.aspro.cloud', 'team.aspro.cloud'] as $tenant) {
            $other = $this->chat('Спасибо', $anchor->received_at->copy()->addMinute(), null, $anchor->user_id, $tenant, $tenant === 'team.aspro.cloud' ? 'Другой Автор' : 'Анна Клиент');
            $this->assertNull(app(MatchAsproChatDiscussion::class)->match($other));
        }
    }

    public function test_parallel_contexts_are_ambiguous_and_current_project_has_priority(): void
    {
        $rbi = Project::factory()->create(['name' => 'RBI']);
        $tekta = Project::factory()->create(['name' => 'Tekta']);
        $first = $this->chat('Вопрос https://rbi.ru', now()->subMinute(), $rbi->id);
        $one = app(ResolveOrCreateProjectTask::class)->handle($first);
        $second = $this->chat('Другая тема https://tekta.ru', now()->subMinute(), $tekta->id, $first->user_id);
        $two = app(ResolveOrCreateProjectTask::class)->handle($second);
        $this->assertNotSame($one->id, $two->id);
        $followup = $this->chat('Поможете?', now(), null, $first->user_id);
        $this->assertNull(app(MatchAsproChatDiscussion::class)->match($followup));
        $followup->update(['project_id' => $tekta->id]);
        $this->assertSame($two->id, app(MatchAsproChatDiscussion::class)->match($followup)->id);
    }

    public function test_spoofed_notification_other_users_and_long_new_topics_do_not_join(): void
    {
        $rbi = Project::factory()->create(['name' => 'RBI']);
        $first = $this->chat('Вопрос https://rbi.ru', now()->subMinute(), $rbi->id);
        app(ResolveOrCreateProjectTask::class)->handle($first);
        $otherUser = $this->chat('Поможете?', now(), null, User::factory()->create()->id);
        $this->assertNull(app(MatchAsproChatDiscussion::class)->match($otherUser));
        $spoof = $this->chat('Поможете?', now(), null, $first->user_id);
        $spoof->update(['sender' => 'notifications@attacker.test']);
        $this->assertNull(app(MatchAsproChatDiscussion::class)->match($spoof));
        $long = $this->chat(str_repeat('Новая подробная задача. ', 20), now(), null, $first->user_id);
        $this->assertNull(app(MatchAsproChatDiscussion::class)->match($long));
    }

    public function test_new_substantive_message_for_same_project_is_not_a_continuation(): void
    {
        $rbi = Project::factory()->create(['name' => 'RBI']);
        $first = $this->chat('Вопрос https://rbi.ru', now()->subMinute(), $rbi->id);
        $one = app(ResolveOrCreateProjectTask::class)->handle($first);
        $next = $this->chat('Нужно обновить документы https://rbi.ru/documents', now(), $rbi->id, $first->user_id);
        $this->assertNotSame($one->id, app(ResolveOrCreateProjectTask::class)->handle($next)->id);
    }

    public function test_manual_correction_and_locked_tasks_are_not_overridden(): void
    {
        $rbi = Project::factory()->create(['name' => 'RBI']);
        $first = $this->chat('Вопрос https://rbi.ru', now()->subMinute(), $rbi->id);
        $task = app(ResolveOrCreateProjectTask::class)->handle($first);
        $followup = $this->chat('Поможете?', now(), null, $first->user_id);
        $followup->analysisCorrections()->create(['field' => 'project_id', 'ai_value' => '1', 'manager_value' => null]);
        $this->assertNull(app(MatchAsproChatDiscussion::class)->match($followup));
        $task->update(['workflow_locked' => true]);
        $other = $this->chat('Спасибо', now(), null, $first->user_id);
        $this->assertNull(app(MatchAsproChatDiscussion::class)->match($other));
    }

    private function chat(string $text, $time, ?int $projectId = null, ?int $userId = null, string $tenant = 'team.aspro.cloud', string $author = 'Анна Клиент'): Message
    {
        return Message::factory()->create(['source' => 'yandex', 'sender' => 'Уведомление Аспро.Cloud <chat@aspro.cloud>',
            'subject' => 'Новое сообщение в чате Аспро.Cloud',
            'body' => "Аспро.Cloud Новое сообщение в чате {$tenant} Пользователь {$author} написал: {$text} Лицензионное соглашение · Поддержка",
            'received_at' => $time, 'classification' => 'technical', 'processing_status' => 'applied', 'project_id' => $projectId,
            'conversation_id' => Conversation::create(['subject' => 'Новое сообщение в чате Аспро.Cloud'])->id] + ($userId !== null ? ['user_id' => $userId] : []));
    }
}
