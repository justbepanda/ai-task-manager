<?php

declare(strict_types=1);

namespace App\Domain\Mail;

use App\Enums\MessageProcessingStatus;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectTask;
use Illuminate\Support\Facades\DB;

final class ResetMailProjectAssignments
{
    public function reset(): array
    {
        return DB::transaction(function (): array {
            $ids = Message::query()->where('source', 'yandex')->pluck('id');
            $counts = ['mail_preserved' => $ids->count(), 'projects_removed' => Project::query()->count()];
            foreach (['hypothesis_metric_events', 'manager_actions', 'project_state_logs', 'events', 'processing_logs', 'analysis_corrections'] as $table) {
                DB::table($table)->whereIn('message_id', $ids)->delete();
            }
            Conversation::query()->whereHas('messages', fn ($q) => $q->where('source', 'yandex'))
                ->whereDoesntHave('messages', fn ($q) => $q->where('source', 'telegram'))
                ->update(['project_id' => null, 'agent_state' => null]);
            Message::query()->whereIn('id', $ids)->orderBy('id')->chunkById(200, function ($messages): void {
                foreach ($messages as $message) {
                    $metadata = $message->metadata ?? [];
                    foreach (['classification_confidence', 'classification_reasons', 'project_match', 'llm_auto_assign', 'auto_assign', 'replay_run'] as $key) {
                        unset($metadata[$key]);
                    }
                    $message->update(['project_id' => null, 'project_task_id' => null, 'classification' => null,
                        'processing_status' => MessageProcessingStatus::Pending, 'ai_summary' => null,
                        'ai_confidence' => null, 'agent_facts' => null, 'requires_manager' => null,
                        'processing_error' => null, 'metadata' => $metadata]);
                }
            });
            // Preserve manually created tasks and tasks containing Telegram messages.
            $counts['automatic_mail_tasks_removed'] = ProjectTask::query()->where('source', '!=', 'manual')
                ->whereDoesntHave('messages', fn ($q) => $q->where('source', 'telegram'))->delete();
            Project::query()->delete();

            return $counts;
        });
    }

    /** Reset only the explicitly selected audit batch; keep projects and other mail intact. */
    public function resetSelected(array $messageIds): array
    {
        return DB::transaction(function () use ($messageIds): array {
            $messages = Message::query()->where('source', 'yandex')->whereIn('id', $messageIds)->lockForUpdate()->get();
            $ids = $messages->modelKeys();
            if (Message::query()->whereIn('id', $ids)->whereHas('analysisCorrections')->exists()
                || Message::query()->whereIn('id', $ids)->whereHas('managerActions', fn ($q) => $q->whereIn('status', ['approved', 'edited', 'rejected']))->exists()
                || ProjectTask::query()->whereIn('id', $messages->pluck('project_task_id')->filter())->where(function ($q): void {
                    $q->where('source', 'manual')->orWhere('workflow_locked', true);
                })->exists()) {
                throw new \RuntimeException('Selected mail has manual corrections or locked tasks; cannot reset automatically.');
            }
            $taskIds = $messages->pluck('project_task_id')->filter()->unique()->all();
            foreach (['hypothesis_metric_events', 'manager_actions', 'project_state_logs', 'events', 'processing_logs'] as $table) {
                DB::table($table)->whereIn('message_id', $ids)->delete();
            }
            DB::table('project_memory_facts')->whereIn('source_message_id', $ids)->where('pinned', false)->delete();
            Conversation::query()->whereIn('id', $messages->pluck('conversation_id')->filter())
                ->whereDoesntHave('messages', fn ($q) => $q->whereNotIn('id', $ids))
                ->update(['project_id' => null, 'agent_state' => null]);
            foreach ($messages as $message) {
                $metadata = $message->metadata ?? [];
                foreach (['classification_confidence', 'classification_reasons', 'project_match', 'llm_auto_assign', 'auto_assign', 'replay_run'] as $key) {
                    unset($metadata[$key]);
                }
                $message->update(['project_id' => null, 'project_task_id' => null, 'classification' => null,
                    'processing_status' => MessageProcessingStatus::Pending, 'ai_summary' => null,
                    'ai_confidence' => null, 'agent_facts' => null, 'requires_manager' => null,
                    'processing_error' => null, 'metadata' => $metadata]);
            }
            $removed = ProjectTask::query()->whereIn('id', $taskIds)->where('source', '!=', 'manual')
                ->where('workflow_locked', false)->whereDoesntHave('messages')->delete();

            return ['selected_mail_reset' => count($ids), 'empty_automatic_tasks_removed' => $removed, 'projects_removed' => 0];
        });
    }

    public function contentDigest(): string
    {
        $hash = hash_init('sha256');
        foreach (Message::query()->orderBy('id')->select(['id', 'source', 'external_id', 'sender', 'recipients', 'cc', 'subject', 'body', 'received_at', 'headers'])->cursor() as $message) {
            hash_update($hash, json_encode($message->getAttributes(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }
        foreach (DB::table('message_raws')->orderBy('id')->cursor() as $raw) {
            hash_update($hash, json_encode((array) $raw, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }

        return hash_final($hash);
    }
}
