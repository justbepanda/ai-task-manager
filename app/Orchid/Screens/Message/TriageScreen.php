<?php

declare(strict_types=1);

namespace App\Orchid\Screens\Message;

use App\Domain\Projects\ProjectMatcher;
use App\Domain\Projects\SuggestUnassignedMessageAssignments;
use App\Domain\Triage\AssignMessageChain;
use App\Enums\MailSource;
use App\Enums\MessageProcessingStatus;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectTask;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Orchid\Support\Facades\Layout;
use Orchid\Support\Facades\Toast;

class TriageScreen extends MessageProjectAssignScreen
{
    public function query(SuggestUnassignedMessageAssignments $suggest): iterable
    {
        $chains = app(AssignMessageChain::class);
        $groups = [];
        foreach ($chains->messages()->orderByDesc('received_at')->orderByDesc('id')->cursor() as $message) {
            $key = $chains->key($message);
            if (! isset($groups[$key])) {
                $groups[$key] = ['message' => $message, 'count' => 0, 'needs_review' => false];
            }
            $groups[$key]['count']++;
            if ($message->source === MailSource::Telegram && in_array($message->metadata['discussion_status'] ?? null, ['pending', 'context_only'], true)) {
                continue;
            }
            $groups[$key]['needs_review'] = $groups[$key]['needs_review'] || $message->project_id === null
                || $message->project_task_id === null || $message->processing_status === MessageProcessingStatus::NeedsManual;
        }
        $groups = array_values(array_filter($groups, fn ($group) => $group['needs_review']));
        $page = max(1, (int) request('page', 1));
        $items = array_slice($groups, ($page - 1) * 20, 20);
        foreach ($items as &$group) {
            $sample = $group['message'];
            $match = app(ProjectMatcher::class)->match($sample);
            $group['suggested_project_id'] = $sample->project_id ?? $match->projectId ?? ($match->candidates[0]->projectId ?? null);
        }
        unset($group);

        return [
            'pendingDiscussionMessages' => Message::query()->where('source', 'telegram')->where('metadata->discussion_status', 'pending')->count(),
            'chains' => new LengthAwarePaginator($items, count($groups), 20, $page, ['path' => request()->url()]),
            'projects' => Project::query()->orderBy('name')->get(),
            'tasks' => ProjectTask::query()->whereNotNull('project_id')->orderByDesc('last_message_at')->get(),
        ];
    }

    public function name(): ?string
    {
        return 'Разобрать';
    }

    public function description(): ?string
    {
        return 'Назначьте всю цепочку проекту и задаче. Почта и Telegram разбираются в одном месте.';
    }

    public function commandBar(): iterable
    {
        return [];
    }

    public function layout(): iterable
    {
        return [Layout::view('orchid.messages.triage')];
    }

    public function assignChain(Request $request, AssignMessageChain $chains)
    {
        $data = $request->validate([
            'message_id' => ['required', 'integer', 'exists:messages,id'],
            'assignments' => ['required', 'array'],
        ]);
        $row = $request->input('assignments.'.$data['message_id'], []);
        $validated = validator($row, [
            'project_id' => ['required', 'integer', 'exists:projects,id'],
            'task_id' => ['nullable', 'integer', 'exists:project_tasks,id'],
            'title' => ['nullable', 'string', 'max:255'],
        ])->validate();
        $task = $chains->assign(Message::query()->findOrFail($data['message_id']),
            Project::query()->findOrFail($validated['project_id']),
            ! empty($validated['task_id']) ? ProjectTask::query()->findOrFail($validated['task_id']) : null,
            $validated['title'] ?? null);
        Toast::info('Цепочка назначена задаче «'.$task->displayLabel().'».');

        return redirect()->route('platform.messages.assign');
    }
}
