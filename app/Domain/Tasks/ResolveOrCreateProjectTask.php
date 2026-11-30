<?php

declare(strict_types=1);

namespace App\Domain\Tasks;

use App\Domain\Projects\ConfirmedMailProject;
use App\Domain\Triage\AssignMessageChain;
use App\Enums\MailSource;
use App\Enums\MessageClassification;
use App\Enums\ProjectTaskSource;
use App\Enums\ProjectTaskStatus;
use App\Models\Message;
use App\Models\ProjectTask;
use Illuminate\Support\Facades\DB;

/**
 * Attach message to a ProjectTask (Redmine/Jira key, or email conversation as task).
 */
final class ResolveOrCreateProjectTask
{
    public function __construct(
        private readonly ProjectTaskKeyExtractor $extractor,
        private readonly TaskWorkflowService $workflow,
    ) {}

    public function handle(Message $message): ?ProjectTask
    {
        if (in_array($message->classification, [MessageClassification::Ignored, MessageClassification::Newsletter, MessageClassification::Personal], true)) {
            return null;
        }

        if ($message->source === MailSource::Telegram && in_array($message->metadata['discussion_status'] ?? null, ['pending', 'review', 'context_only'], true)) {
            return null;
        }
        // Empty IMAP fetches must not become tasks (same rule as PersistIncomingMessage).
        if (trim((string) $message->sender) === ''
            && trim((string) ($message->subject ?? '')) === ''
            && trim((string) ($message->body ?? '')) === '') {
            return null;
        }

        return DB::transaction(function () use ($message): ?ProjectTask {
            $message = Message::query()->lockForUpdate()->find($message->id);
            if ($message === null) {
                return null;
            }

            $extracted = $this->extractor->extract($message);
            $sourceStatus = null;
            $manuallyAttached = $message->project_task_id !== null
                && $message->analysisCorrections()->where('field', 'project_task_id')->exists();
            $previousAssignment = $manuallyAttached ? null : app(AssignMessageChain::class)->previousAssignment($message);
            if ($message->source === MailSource::Telegram && ($message->metadata['discussion_status'] ?? null) === 'assigned' && $message->project_task_id !== null) {
                $task = ProjectTask::query()->find($message->project_task_id);
            } elseif ($previousAssignment !== null) {
                $task = $previousAssignment;
            } elseif ($manuallyAttached) {
                $task = ProjectTask::query()->find($message->project_task_id);
            } elseif ($extracted !== null) {
                $sourceStatus = $extracted['status'];
                $task = $this->upsertExternalTask($message, $extracted);
            } else {
                $task = $this->upsertEmailThreadTask($message);
            }

            if ($task === null) {
                return null;
            }

            $dirty = false;
            if ($message->project_task_id !== $task->id) {
                $message->project_task_id = $task->id;
                $dirty = true;
            }
            if (($message->project_id === null || $previousAssignment !== null || $manuallyAttached) && $task->project_id !== null) {
                $message->project_id = $task->project_id;
                $dirty = true;
            }
            if ($dirty) {
                $message->save();
            }

            $this->workflow->noteNewestMessage($task, $message, $sourceStatus, $task->wasRecentlyCreated);

            if ($task->last_message_at === null
                || ($message->received_at !== null && $message->received_at >= $task->last_message_at)) {
                $task->last_message_at = $message->received_at ?? now();
            }
            if ($task->project_id === null && $message->project_id !== null) {
                $task->project_id = $message->project_id;
            }
            $task->save();

            return $task->fresh();
        });
    }

    /**
     * @param  array{
     *     source: ProjectTaskSource,
     *     external_key: string,
     *     title: string|null,
     *     status: ProjectTaskStatus|null
     * }  $extracted
     */
    private function upsertExternalTask(Message $message, array $extracted): ProjectTask
    {
        $task = ProjectTask::query()->firstOrNew([
            'source' => $extracted['source']->value,
            'external_key' => $extracted['external_key'],
        ]);

        if (! $task->exists) {
            $task->project_id = $message->project_id;
            $task->title = $extracted['title'] ?: ('#'.$extracted['external_key']);
            $task->status = $extracted['status'] ?? ProjectTaskStatus::Open;
        } elseif ($task->last_message_at === null
            || ($message->received_at !== null && $message->received_at >= $task->last_message_at)) {
            if ($task->project_id === null && $message->project_id !== null) {
                $task->project_id = $message->project_id;
            }
            if (is_string($extracted['title']) && $extracted['title'] !== '') {
                $task->title = $extracted['title'];
            }
            if ($extracted['status'] instanceof ProjectTaskStatus) {
                $task->status = $extracted['status'];
            }
        }

        $task->save();

        return $task;
    }

    private function upsertEmailThreadTask(Message $message): ?ProjectTask
    {
        if ($task = app(MatchSiteLeadNotification::class)->match($message)) {
            return $task;
        }
        $asproChat = app(MatchAsproChatDiscussion::class);
        if ($task = $asproChat->match($message)) {
            return $task;
        }
        $chatAnchor = $asproChat->descriptor($message) !== null && $message->project_id !== null
            && app(ConfirmedMailProject::class)->existing($message)?->id === $message->project_id;
        if ((! $chatAnchor || $message->classification !== MessageClassification::Technical) && in_array($message->classification, [
            MessageClassification::Ignored,
            MessageClassification::Newsletter,
            MessageClassification::Personal,
            MessageClassification::Technical,
        ], true)) {
            return null;
        }

        $message->loadMissing('conversation');
        $conversation = $message->conversation;
        if ($conversation === null) {
            return null;
        }

        if ($task = app(MatchEmailDiscussion::class)->match($message)) {
            return $task;
        }

        // Client/unknown (and unclassified) mail: one conversation = one task.
        $key = (string) ($conversation->external_thread_id ?: ('conversation:'.$conversation->id));

        $task = ProjectTask::query()->firstOrNew([
            'source' => ($message->source === MailSource::Telegram
                ? ProjectTaskSource::Telegram : ProjectTaskSource::EmailThread)->value,
            'external_key' => $key,
        ]);

        if (! $task->exists) {
            $task->project_id = $message->project_id ?? $conversation->project_id;
            $task->title = $conversation->subject ?: ($message->subject ?: 'Переписка #'.$conversation->id);
            $task->status = ProjectTaskStatus::Open;
        } elseif ($task->project_id === null) {
            $task->project_id = $message->project_id ?? $conversation->project_id;
        }

        $task->save();

        if ($conversation->project_id === null && $task->project_id !== null) {
            $conversation->project_id = $task->project_id;
            $conversation->save();
        }

        return $task;
    }
}
