<?php

declare(strict_types=1);

namespace App\Domain\Tasks;

use App\Enums\MailSource;
use App\Enums\MessageClassification;
use App\Enums\MessageProcessingStatus;
use App\Jobs\AnalyzeMessageJob;
use App\Models\AnalysisCorrection;
use App\Models\Message;
use App\Models\ProjectTask;
use Illuminate\Support\Facades\DB;

final class AttachMessagesToProjectTask
{
    public function __construct(
        private readonly TaskWorkflowService $workflow,
    ) {}

    /**
     * @param  list<int>  $messageIds
     */
    public function attach(ProjectTask $task, array $messageIds, bool $sameSubject = false, bool $wholeConversation = false): int
    {
        $ids = array_values(array_unique(array_map('intval', $messageIds)));
        if ($wholeConversation) {
            $conversationIds = Message::query()->whereIn('id', $ids)->whereNotNull('conversation_id')->pluck('conversation_id');
            $ids = array_values(array_unique(array_merge($ids,
                Message::query()->whereIn('conversation_id', $conversationIds)->pluck('id')->all(),
            )));
        }
        if ($sameSubject) {
            $ids = $this->expandSameSubject($ids);
        }

        if ($ids === []) {
            return 0;
        }

        return DB::transaction(function () use ($task, $ids): int {
            $task = ProjectTask::query()->lockForUpdate()->findOrFail($task->id);
            $messages = Message::query()->whereIn('id', $ids)->orderBy('received_at')->get();
            if ($task->project_id === null) {
                $task->project_id = $messages->firstWhere('project_id', '!=', null)?->project_id;
            }
            $moved = 0;
            $newest = null;

            foreach ($messages as $message) {
                if ($message->classification === MessageClassification::Ignored) {
                    continue;
                }

                $previousTaskId = $message->project_task_id;
                $dirty = false;

                if ($previousTaskId !== $task->id) {
                    $message->project_task_id = $task->id;
                    $dirty = true;
                    AnalysisCorrection::query()->create([
                        'message_id' => $message->id,
                        'field' => 'project_task_id',
                        'ai_value' => $previousTaskId !== null ? (string) $previousTaskId : null,
                        'manager_value' => (string) $task->id,
                    ]);
                }

                if ($task->project_id !== null && $message->project_id !== $task->project_id) {
                    $message->project_id = $task->project_id;
                    $dirty = true;
                }

                if ($message->source === MailSource::Telegram && ($message->metadata['discussion_status'] ?? null) !== 'assigned') {
                    $message->metadata = array_merge($message->metadata ?? [], ['discussion_status' => 'assigned']);
                    $dirty = true;
                }
                if ($dirty) {
                    if ($task->project_id !== null && $message->processing_status === MessageProcessingStatus::NeedsManual) {
                        $message->processing_status = MessageProcessingStatus::Classified;
                    }
                    $message->save();
                    $message->events()->update(['project_id' => $task->project_id]);
                    $message->managerActions()->update(['project_id' => $task->project_id]);
                    $moved++;
                }

                if ($newest === null
                    || ($message->received_at !== null && ($newest->received_at === null || $message->received_at >= $newest->received_at))) {
                    $newest = $message;
                }

                if ($task->project_id === null && $message->project_id !== null) {
                    $task->project_id = $message->project_id;
                }
            }

            if ($newest !== null) {
                $extracted = (new ProjectTaskKeyExtractor)->extract($newest);
                $this->workflow->noteNewestMessage(
                    $task,
                    $newest,
                    $extracted['status'] ?? null,
                    false,
                );

                $latestAt = $newest->received_at;
                if ($latestAt !== null && ($task->last_message_at === null || $latestAt >= $task->last_message_at)) {
                    $task->last_message_at = $latestAt;
                }
                $task->save();
                if ($moved > 0 && $task->project_id !== null) {
                    $latest = $task->messages()->orderByDesc('received_at')->orderByDesc('id')->first();
                    if ($latest !== null) {
                        AnalyzeMessageJob::dispatch($latest->id, refresh: true)->afterCommit();
                    }
                }
            }

            return $moved;
        });
    }

    /**
     * @param  list<int>  $seedIds
     * @return list<int>
     */
    private function expandSameSubject(array $seedIds): array
    {
        $seeds = Message::query()->whereIn('id', $seedIds)->get(['id', 'subject']);
        $wanted = [];
        foreach ($seeds as $seed) {
            $normalized = MailSubjectGroupKey::normalizeTitle(
                MailSubjectGroupKey::stripPrefixes((string) ($seed->subject ?? '')),
            );
            if ($normalized !== '') {
                $wanted[$normalized] = true;
            }
        }

        if ($wanted === []) {
            return $seedIds;
        }

        $ids = $seedIds;
        Message::query()
            ->where(function ($query): void {
                $query->whereNull('classification')
                    ->orWhere('classification', '!=', MessageClassification::Ignored->value);
            })
            ->whereNotNull('subject')
            ->orderBy('id')
            ->select(['id', 'subject'])
            ->chunkById(300, function ($rows) use (&$ids, $wanted): void {
                foreach ($rows as $row) {
                    $normalized = MailSubjectGroupKey::normalizeTitle(
                        MailSubjectGroupKey::stripPrefixes((string) ($row->subject ?? '')),
                    );
                    if ($normalized !== '' && isset($wanted[$normalized])) {
                        $ids[] = (int) $row->id;
                    }
                }
            });

        return array_values(array_unique($ids));
    }
}
