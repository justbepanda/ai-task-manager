<?php

declare(strict_types=1);

namespace App\Domain\Tasks;

use App\Enums\MessageClassification;
use App\Enums\ProjectTaskSource;
use App\Enums\ProjectTaskStatus;
use App\Enums\TaskWorkflowStatus;
use App\Models\Message;
use App\Models\ProjectTask;

/**
 * Pull technical mail with the same tracker key or the same subject onto one task.
 */
final class GroupMessagesBySubject
{
    public function __construct(
        private readonly ProjectTaskKeyExtractor $extractor,
    ) {}

    /**
     * @return array{groups: int, moved: int}
     */
    public function handle(): array
    {
        $this->releaseShortSubjectBuckets();

        /** @var array<string, list<int>> $groups */
        $groups = [];

        Message::query()
            ->where(function ($query): void {
                $query->whereNull('classification')
                    ->orWhere('classification', '!=', MessageClassification::Ignored->value);
            })
            ->whereDoesntHave('analysisCorrections', fn ($q) => $q->where('field', 'project_task_id'))
            ->orderBy('id')
            ->select(['id', 'subject', 'classification'])
            ->chunkById(300, function ($rows) use (&$groups): void {
                foreach ($rows as $row) {
                    $subject = (string) ($row->subject ?? '');
                    $key = MailSubjectGroupKey::groupKey($subject);
                    if ($key === null && $row->classification === MessageClassification::Technical) {
                        $key = MailSubjectGroupKey::looseSubjectKey($subject);
                    }
                    if ($key === null) {
                        continue;
                    }
                    $groups[$key][] = (int) $row->id;
                }
            });

        $groupCount = 0;
        $moved = 0;

        foreach ($groups as $key => $ids) {
            if (count($ids) < 2) {
                continue;
            }

            $messages = Message::query()->whereIn('id', $ids)->orderByDesc('received_at')->get();
            $task = $this->resolveTask($key, $messages->all());
            if ($task === null) {
                continue;
            }

            $groupCount++;
            foreach ($messages as $message) {
                if ($message->project_task_id === $task->id) {
                    continue;
                }
                $message->project_task_id = $task->id;
                if ($task->project_id !== null && $message->project_id === null) {
                    $message->project_id = $task->project_id;
                }
                if ($task->project_id === null && $message->project_id !== null) {
                    $task->project_id = $message->project_id;
                    $task->save();
                }
                $message->save();
                $moved++;
            }

            $newest = $messages->first();
            if ($newest?->received_at !== null
                && ($task->last_message_at === null || $newest->received_at >= $task->last_message_at)) {
                $task->last_message_at = $newest->received_at;
                $task->save();
            }
        }

        return ['groups' => $groupCount, 'moved' => $moved];
    }

    /**
     * Undo buckets created from a short repeated subject. Those letters are separate incidents.
     */
    private function releaseShortSubjectBuckets(): void
    {
        ProjectTask::query()
            ->where('source', ProjectTaskSource::Subject->value)
            ->orderBy('id')
            ->each(function (ProjectTask $task): void {
                $normalized = MailSubjectGroupKey::normalizeTitle(
                    MailSubjectGroupKey::stripPrefixes((string) ($task->title ?? '')),
                );
                if (mb_strlen($normalized) >= 40) {
                    return;
                }

                Message::query()
                    ->where('project_task_id', $task->id)
                    ->update(['project_task_id' => null]);
                $task->executors()->detach();
                $task->delete();
            });
    }

    /**
     * @param  list<Message>  $messages  newest first
     */
    private function resolveTask(string $key, array $messages): ?ProjectTask
    {
        $counts = [];
        foreach ($messages as $message) {
            if ($message->project_task_id === null) {
                continue;
            }
            $counts[$message->project_task_id] = ($counts[$message->project_task_id] ?? 0) + 1;
        }

        if ($counts !== []) {
            arsort($counts);
            $task = ProjectTask::query()->find((int) array_key_first($counts));
            if ($task !== null) {
                return $task;
            }
        }

        $messages = array_values($messages);
        $sample = $messages[0] ?? null;
        if ($sample === null) {
            return null;
        }

        $extracted = $this->extractor->extract($sample);
        if ($extracted !== null) {
            $task = ProjectTask::query()->firstOrNew([
                'source' => $extracted['source']->value,
                'external_key' => $extracted['external_key'],
            ]);
            if (! $task->exists) {
                $task->project_id = $sample->project_id;
                $task->title = $extracted['title'] ?: $sample->subject;
                $task->status = $extracted['status'] ?? ProjectTaskStatus::Open;
                $task->workflow_status = TaskWorkflowStatus::NeedsReply;
            }
            $task->save();

            return $task;
        }

        $source = str_starts_with($key, 'redmine:')
            ? ProjectTaskSource::Redmine
            : (str_starts_with($key, 'jira:') ? ProjectTaskSource::Jira : ProjectTaskSource::Subject);
        $external = match (true) {
            str_starts_with($key, 'redmine:') => substr($key, 8),
            str_starts_with($key, 'jira:') => substr($key, 5),
            default => $key,
        };

        $task = ProjectTask::query()->firstOrNew([
            'source' => $source->value,
            'external_key' => $external,
        ]);
        if (! $task->exists) {
            $task->project_id = $sample->project_id;
            $task->title = MailSubjectGroupKey::stripPrefixes((string) ($sample->subject ?? '')) ?: $key;
            $task->status = ProjectTaskStatus::Open;
            $task->workflow_status = TaskWorkflowStatus::InProgress;
        }
        $task->save();

        return $task;
    }
}
