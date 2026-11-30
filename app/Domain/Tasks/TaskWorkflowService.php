<?php

declare(strict_types=1);

namespace App\Domain\Tasks;

use App\Enums\MailSource;
use App\Enums\MessageClassification;
use App\Enums\ProjectTaskStatus;
use App\Enums\TaskWorkflowStatus;
use App\Models\Message;
use App\Models\ProjectTask;

/**
 * Manager-facing task state. Source status (Redmine hint) stays on project_tasks.status.
 * workflow_locked means a person chose the state; a newer letter still reopens a closed task.
 */
final class TaskWorkflowService
{
    public function noteNewestMessage(
        ProjectTask $task,
        Message $message,
        ?ProjectTaskStatus $sourceStatus,
        bool $created,
    ): void {
        $incomingAt = $message->received_at;
        $isNewest = $created
            || $task->last_message_at === null
            || $incomingAt === null
            || $incomingAt >= $task->last_message_at;

        if (! $isNewest) {
            return;
        }

        $workflow = $task->workflow_status ?? TaskWorkflowStatus::NeedsReply;
        if (! $created && $workflow === TaskWorkflowStatus::Closed) {
            $closedAt = $task->closed_at;
            $arrivedAfterClose = $closedAt === null
                || ($incomingAt !== null && $incomingAt->greaterThan($closedAt));
            if ($arrivedAfterClose) {
                // Tracker may still say «closed» on a new comment: it is new work for the manager.
                $this->reopen($task, $message, $sourceStatus === ProjectTaskStatus::Done ? null : $sourceStatus);
            }

            return;
        }

        if ($sourceStatus === ProjectTaskStatus::Done && ($created || ! $task->workflow_locked)) {
            $this->close($task, locked: false, at: $incomingAt);

            return;
        }

        if ($created) {
            $task->workflow_status = $this->targetFromSource($message, $sourceStatus);
            $task->workflow_locked = false;
            $task->closed_at = null;
            $task->save();
        }
    }

    public function setManual(ProjectTask $task, TaskWorkflowStatus $status): void
    {
        $task->workflow_status = $status;
        $task->workflow_locked = true;
        $task->closed_at = $status === TaskWorkflowStatus::Closed ? now() : null;
        $task->save();
    }

    /**
     * @param  array<string, mixed>  $rawPayload
     */
    public function applyFromAnalysis(Message $message, array $rawPayload): void
    {
        $message->loadMissing('projectTask');
        $task = $message->projectTask;
        if ($task === null || $task->workflow_locked) {
            return;
        }

        if (($task->workflow_status ?? null) === TaskWorkflowStatus::Closed) {
            return;
        }

        // Jobs can finish out of order. An old result must not overwrite a newer task state.
        if ($task->messages()->where(function ($query) use ($message): void {
            $query->where('received_at', '>', $message->received_at)
                ->orWhere(function ($sameTime) use ($message): void {
                    $sameTime->where('received_at', $message->received_at)->where('id', '>', $message->id);
                });
        })->exists()) {
            return;
        }

        $suggested = $rawPayload['task_workflow'] ?? null;
        $status = is_string($suggested) ? TaskWorkflowStatus::tryFrom($suggested) : null;
        if ($status === null) {
            $status = $this->infer($message, $rawPayload);
        }

        if ($status === null || $status === $task->workflow_status) {
            return;
        }

        $task->workflow_status = $status;
        $task->closed_at = $status === TaskWorkflowStatus::Closed ? now() : null;
        $task->save();
    }

    public function refreshFromLatest(ProjectTask $task): void
    {
        if ($task->workflow_locked) {
            return;
        }

        $latest = $task->messages()->orderByDesc('received_at')->orderByDesc('id')->first();
        if ($latest === null) {
            return;
        }

        $extracted = (new ProjectTaskKeyExtractor)->extract($latest);
        $sourceStatus = $extracted['status'] ?? null;

        if ($sourceStatus === ProjectTaskStatus::Done) {
            $this->close($task, locked: false, at: $latest->received_at);

            return;
        }

        $task->workflow_status = $this->infer($latest, [
            'agent_facts' => $latest->agent_facts,
        ]) ?? $this->targetFromSource($latest, $sourceStatus);
        $task->closed_at = null;
        $task->save();
    }

    public function reopen(ProjectTask $task, Message $message, ?ProjectTaskStatus $sourceStatus): void
    {
        $task->workflow_status = $this->targetFromSource($message, $sourceStatus);
        $task->workflow_locked = false;
        $task->closed_at = null;
        $task->save();
    }

    private function close(ProjectTask $task, bool $locked, mixed $at): void
    {
        $task->workflow_status = TaskWorkflowStatus::Closed;
        $task->workflow_locked = $locked;
        $task->closed_at = $at ?? now();
        $task->save();
    }

    private function targetFromSource(Message $message, ?ProjectTaskStatus $sourceStatus): TaskWorkflowStatus
    {
        return match ($sourceStatus) {
            ProjectTaskStatus::Feedback => TaskWorkflowStatus::NeedsReply,
            ProjectTaskStatus::InProgress => TaskWorkflowStatus::InProgress,
            ProjectTaskStatus::Done => TaskWorkflowStatus::Closed,
            ProjectTaskStatus::Open => TaskWorkflowStatus::NeedsReply,
            default => $message->classification === MessageClassification::Technical
                ? TaskWorkflowStatus::InProgress
                : TaskWorkflowStatus::NeedsReply,
        };
    }

    /**
     * @param  array<string, mixed>  $rawPayload
     */
    private function infer(Message $message, array $rawPayload): ?TaskWorkflowStatus
    {
        $facts = $rawPayload['agent_facts'] ?? $message->agent_facts;
        if (! is_array($facts)) {
            $facts = [];
        }

        $waiting = mb_strtolower(trim((string) ($facts['waiting_for'] ?? '')));
        $blob = mb_strtolower(trim(
            (string) ($message->ai_summary ?? '')
            .' '.(string) ($message->subject ?? '')
            .' '.$waiting
        ));

        if ($message->source === MailSource::Telegram && ($message->metadata['outgoing'] ?? false)) {
            return TaskWorkflowStatus::WaitingClient;
        }

        if ($message->requires_manager === true) {
            return TaskWorkflowStatus::NeedsReply;
        }

        $sender = mb_strtolower((string) $message->sender);
        foreach (config('mail_providers.own_domains', []) as $domain) {
            if (is_string($domain) && $domain !== '' && str_contains($sender, mb_strtolower($domain))) {
                return TaskWorkflowStatus::WaitingClient;
            }
        }

        if ($waiting !== '' && (str_contains($waiting, 'клиент') || str_contains($waiting, 'client'))) {
            return TaskWorkflowStatus::WaitingClient;
        }

        if (str_contains($blob, 'тестирован') || str_contains($blob, 'на тест') || str_contains($blob, 'проверить на')) {
            return TaskWorkflowStatus::NeedsTesting;
        }

        if ($message->requires_manager === false && in_array($message->classification, [
            MessageClassification::Client,
            MessageClassification::SiteLead,
        ], true)) {
            return TaskWorkflowStatus::WaitingClient;
        }

        if ($message->classification === MessageClassification::Technical) {
            return TaskWorkflowStatus::InProgress;
        }

        return null;
    }
}
