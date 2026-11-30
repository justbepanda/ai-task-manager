<?php

declare(strict_types=1);

namespace App\Domain\Triage;

use App\Domain\Tasks\AttachMessagesToProjectTask;
use App\Domain\Tasks\MailSubjectGroupKey;
use App\Domain\Tasks\ProjectTaskService;
use App\Enums\MailSource;
use App\Enums\MessageClassification;
use App\Enums\ProjectTaskSource;
use App\Enums\TaskWorkflowStatus;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectTask;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AssignMessageChain
{
    public function key(Message $message): string
    {
        if ($message->source === MailSource::Yandex && $message->project_task_id !== null
            && $message->projectTask?->source === ProjectTaskSource::EmailThread) {
            return 'email-task:'.$message->user_id.':'.$message->project_task_id;
        }

        return $this->threadKey($message);
    }

    private function threadKey(Message $message): string
    {
        $tracker = $message->source !== MailSource::Telegram ? MailSubjectGroupKey::groupKey((string) $message->subject) : null;

        return $tracker !== null ? 'tracker:'.$message->user_id.':'.$tracker
            : ($message->conversation_id !== null ? 'conversation:'.$message->conversation_id : 'message:'.$message->id);
    }

    public function messages()
    {
        return Message::query()->where(function ($query): void {
            $query->whereNull('classification')->orWhereNotIn('classification', [
                MessageClassification::Ignored->value, MessageClassification::Newsletter->value, MessageClassification::Personal->value,
            ]);
        });
    }

    public function previousAssignment(Message $incoming): ?ProjectTask
    {
        $key = $this->threadKey($incoming);
        $corrected = Message::query()->where('user_id', $incoming->user_id)
            ->whereNotNull('project_task_id')
            ->whereHas('analysisCorrections', fn ($query) => $query->where('field', 'project_task_id'))
            ->orderByDesc('updated_at')->orderByDesc('id');
        if ($incoming->conversation_id !== null && ! str_starts_with($key, 'tracker:')) {
            $corrected->where('conversation_id', $incoming->conversation_id);
        }
        foreach ($corrected->cursor() as $message) {
            if ($this->threadKey($message) === $key && ($task = $message->projectTask) !== null) {
                return $task;
            }
        }

        return null;
    }

    public function assign(Message $seed, Project $project, ?ProjectTask $task, ?string $title = null): ProjectTask
    {
        if ($task !== null && $task->project_id !== $project->id) {
            throw ValidationException::withMessages(['assignment' => 'Выбранная задача принадлежит другому проекту.']);
        }

        return DB::transaction(function () use ($seed, $project, $task, $title): ProjectTask {
            $key = $this->key($seed);
            $ids = [];
            foreach ($this->messages()->cursor() as $message) {
                if ($this->key($message) === $key) {
                    $ids[] = $message->id;
                }
            }
            if ($ids === []) {
                throw ValidationException::withMessages(['assignment' => 'В цепочке нет сообщений для назначения.']);
            }
            $task ??= app(ProjectTaskService::class)->createManual($project->id, $title ?: ($seed->subject ?: 'Новая задача'), TaskWorkflowStatus::NeedsReply);
            app(AttachMessagesToProjectTask::class)->attach($task, $ids, wholeConversation: true);
            $conversationIds = Message::query()->whereIn('id', $ids)->whereNotNull('conversation_id')->pluck('conversation_id');
            Conversation::query()->whereIn('id', $conversationIds)->update(['project_id' => $project->id]);

            return $task;
        });
    }
}
