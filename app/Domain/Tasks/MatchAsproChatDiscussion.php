<?php

declare(strict_types=1);

namespace App\Domain\Tasks;

use App\Domain\Projects\ConfirmedMailProject;
use App\Enums\MailSource;
use App\Models\Message;
use App\Models\ProjectTask;
use App\Support\EmailAddress;
use App\Support\MailRoutingText;

/** Recover only short continuations of a recent, explicitly identified Aspro chat message. */
final class MatchAsproChatDiscussion
{
    public function descriptor(Message $message): ?array
    {
        if ($message->source !== MailSource::Yandex
            || trim((string) $message->subject) !== 'Новое сообщение в чате Аспро.Cloud'
            || ! in_array(EmailAddress::extract($message->sender), ['chat@aspro.cloud', 'notifications@aspro.cloud'], true)) {
            return null;
        }
        $body = MailRoutingText::compact($message->body);
        if (! preg_match('/Новое сообщение в чате ([a-z0-9-]+\.(?:aspro\.cloud|aspro\.ru)) Пользователь (.{2,100}?) написал:\s*(.*?)\s*Лицензионное соглашение/u', $body, $match)) {
            return null;
        }

        return ['tenant' => $match[1], 'author' => $match[2], 'text' => trim($match[3])];
    }

    public function match(Message $incoming): ?ProjectTask
    {
        $info = $this->descriptor($incoming);
        if ($info === null || $incoming->received_at === null || mb_strlen($info['text']) > 120
            || ! preg_match('/^(?:|правильно\\s+так[.!]?|вот(?:\\s+так)?[.!:]?|поможете(?:\\s+(?:это\\s+)?исправить)?\\??|спасибо(?:\\s+большое)?[.!]?|да[.!]?|нет[.!]?|(?:это\\s+)?верно[.!]?|сможете\\s+(?:помочь|исправить)\\??)$/iu', $info['text'])
            || $incoming->analysisCorrections()->whereIn('field', ['project_id', 'project_task_id'])->exists()) {
            return null;
        }
        $candidates = Message::query()->where('source', 'yandex')->where('user_id', $incoming->user_id)
            ->where('id', '!=', $incoming->id)->whereNotNull('project_task_id')->whereNotNull('project_id')
            ->whereIn('classification', ['client', 'unknown', 'technical'])
            ->whereNotIn('processing_status', ['pending', 'failed'])
            ->whereBetween('received_at', [$incoming->received_at->copy()->subMinutes(2), $incoming->received_at])
            ->whereHas('projectTask', fn ($q) => $q->where('source', 'email_thread')->where('workflow_locked', false))
            ->whereDoesntHave('analysisCorrections', fn ($q) => $q->whereIn('field', ['project_id', 'project_task_id']))
            ->with(['projectTask.project'])->get();
        $tasks = [];
        foreach ($candidates as $candidate) {
            $other = $this->descriptor($candidate);
            $task = $candidate->projectTask;
            if ($other === null || $other['tenant'] !== $info['tenant'] || $other['author'] !== $info['author']
                || $task->project_id !== $candidate->project_id || $task->project?->status?->value !== 'active'
                || ($incoming->project_id !== null && $incoming->project_id !== $task->project_id)) {
                continue;
            }
            // An inferred continuation cannot extend the window indefinitely.
            $confirmed = app(ConfirmedMailProject::class)->existing($candidate);
            if ($confirmed?->id !== $task->project_id) {
                continue;
            }
            $ownProject = app(ConfirmedMailProject::class)->existing($incoming);
            if ($ownProject !== null && $ownProject->id !== $task->project_id) {
                continue;
            }
            $tasks[$task->id] = $task;
        }

        return count($tasks) === 1 ? array_values($tasks)[0] : null;
    }
}
