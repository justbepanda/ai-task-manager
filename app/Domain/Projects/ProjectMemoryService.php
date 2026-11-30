<?php

declare(strict_types=1);

namespace App\Domain\Projects;

use App\Enums\ProjectMemoryKind;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectMemoryFact;

final class ProjectMemoryService
{
    /**
     * @param  array<string, mixed>|null  $agentFacts
     * @param  array<string, mixed>  $rawPayload
     */
    public function recordFromAnalysis(Project $project, Message $message, ?array $agentFacts, array $rawPayload): int
    {
        $items = $rawPayload['project_facts'] ?? null;
        if (! is_array($items)) {
            return 0;
        }

        $stored = 0;
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $kind = is_string($item['kind'] ?? null)
                ? (ProjectMemoryKind::tryFrom($item['kind']) ?? ProjectMemoryKind::Note)
                : ProjectMemoryKind::Note;
            $text = trim((string) ($item['text'] ?? ''));
            if ($this->add($project, $kind, $text, $message->id, pinned: false) !== null) {
                $stored++;
            }
        }

        return $stored;
    }

    public function add(
        Project $project,
        ProjectMemoryKind $kind,
        string $body,
        ?int $sourceMessageId = null,
        bool $pinned = false,
    ): ?ProjectMemoryFact {
        $body = trim(preg_replace('/\s+/u', ' ', $body) ?? '');
        if ($body === '') {
            return null;
        }
        if (mb_strlen($body) > 500) {
            $body = mb_substr($body, 0, 497).'…';
        }

        $needle = mb_strtolower($body);
        $exists = ProjectMemoryFact::query()
            ->where('project_id', $project->id)
            ->get(['id', 'body'])
            ->contains(fn (ProjectMemoryFact $fact): bool => mb_strtolower($fact->body) === $needle);

        if ($exists) {
            return null;
        }

        return ProjectMemoryFact::query()->create([
            'project_id' => $project->id,
            'kind' => $kind,
            'body' => $body,
            'pinned' => $pinned,
            'source_message_id' => $sourceMessageId,
        ]);
    }

    /**
     * Seed durable notes from facts already stored on messages. Does not call the model.
     */
    public function backfillFromMessages(Project $project, int $limit = 8): int
    {
        $stored = 0;
        $messages = Message::query()
            ->where('project_id', $project->id)
            ->whereNotNull('agent_facts')
            ->orderByDesc('received_at')
            ->limit(40)
            ->get(['id', 'agent_facts']);

        foreach ($messages as $message) {
            if ($stored >= $limit) {
                break;
            }
            $facts = is_array($message->agent_facts) ? $message->agent_facts : [];
            $waiting = trim((string) ($facts['waiting_for'] ?? ''));
            if ($waiting !== '' && $this->add($project, ProjectMemoryKind::Note, 'Ждём: '.$waiting, $message->id) !== null) {
                $stored++;
            }

            foreach ($facts['key_points'] ?? [] as $point) {
                if ($stored >= $limit || ! is_string($point)) {
                    continue;
                }
                if ($this->add($project, ProjectMemoryKind::Note, $point, $message->id) !== null) {
                    $stored++;
                }
            }
        }

        return $stored;
    }
}
