<?php

declare(strict_types=1);

namespace App\Orchid\Screens\Task;

use App\Enums\ProjectTaskSource;
use App\Enums\ProjectTaskStatus;
use App\Enums\TaskWorkflowStatus;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Orchid\Layouts\Dashboard\ClickableMetricsLayout;
use App\Orchid\Layouts\Task\ProjectTaskListLayout;
use Illuminate\Http\Request;
use Orchid\Screen\Actions\Button;
use Orchid\Screen\Actions\Link;
use Orchid\Screen\Fields\Group;
use Orchid\Screen\Fields\Input;
use Orchid\Screen\Fields\Select;
use Orchid\Screen\Screen;
use Orchid\Support\Facades\Layout;

class ProjectTaskListScreen extends Screen
{
    public function query(Request $request): iterable
    {
        $filter = $request->input('filter', []);
        if (! is_array($filter)) {
            $filter = [];
        }

        $query = ProjectTask::query()
            ->with(['project', 'managerExecutor', 'latestMessage'])
            ->withCount(['messages', 'messages as pending_actions_count' => fn ($q) => $q->whereHas('managerActions', fn ($a) => $a->where('status', 'pending'))])
            ->orderByRaw("case workflow_status when 'needs_reply' then 1 when 'needs_testing' then 2 when 'waiting_client' then 3 when 'in_progress' then 4 when 'closed' then 5 else 6 end")
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');

        if (! empty($filter['project_id'])) {
            if ($filter['project_id'] === 'none') {
                $query->whereNull('project_id');
            } else {
                $query->where('project_id', (int) $filter['project_id']);
            }
        }

        if (! empty($filter['workflow_status'])) {
            $query->where('workflow_status', $filter['workflow_status']);
        }

        if (! empty($filter['status'])) {
            $query->where('status', $filter['status']);
        }

        if (! empty($filter['source'])) {
            $query->where('source', $filter['source']);
        }

        if (($filter['focus'] ?? '') === 'attention') {
            $query->where(fn ($q) => $q->whereIn('workflow_status', ['needs_reply', 'needs_testing'])->orWhereHas('messages.managerActions', fn ($a) => $a->where('status', 'pending')));
        } elseif (($filter['focus'] ?? '') === 'unassigned') {
            $query->whereNull('project_id')->where(fn ($q) => $q->where('workflow_status', '!=', 'closed')->orWhereNull('workflow_status'));
        }

        $countQuery = ProjectTask::query();
        if (! empty($filter['project_id'])) {
            $filter['project_id'] === 'none' ? $countQuery->whereNull('project_id') : $countQuery->where('project_id', (int) $filter['project_id']);
        }
        foreach (['source', 'status'] as $field) {
            if (! empty($filter[$field])) {
                $countQuery->where($field, $filter[$field]);
            }
        }
        $counts = $countQuery->selectRaw('workflow_status, count(*) as total')
            ->groupBy('workflow_status')->pluck('total', 'workflow_status');
        $workflow = [];
        foreach (TaskWorkflowStatus::cases() as $status) {
            $workflow[$status->value] = [
                'value' => (int) ($counts[$status->value] ?? 0),
                'tone' => $status->value,
                'active' => ($filter['workflow_status'] ?? '') === $status->value,
                'url' => route($this->listRoute(), ['filter' => array_merge($filter, ['workflow_status' => $status->value, 'focus' => 'all'])]),
            ];
        }

        return [
            'workflow' => $workflow,
            'filter' => $filter,
            'tasks' => $query->paginate(30)->appends(['filter' => $filter]),
        ];
    }

    public function name(): ?string
    {
        return 'Задачи';
    }

    public function description(): ?string
    {
        return 'Сначала то, где нужно ответить или проверить. Закрытая задача снова откроется, когда придёт новое письмо.';
    }

    public function commandBar(): iterable
    {
        return [
            Link::make('Новая задача')
                ->icon('bs.plus-circle')
                ->route('platform.tasks.create'),
        ];
    }

    public function layout(): iterable
    {
        $projects = ['none' => 'Без проекта']
            + Project::query()->orderBy('name')->pluck('name', 'id')->all();

        return [
            new ClickableMetricsLayout([
                'Нужно ответить' => 'workflow.needs_reply',
                'Нужно тестирование' => 'workflow.needs_testing',
                'Ждёт клиента' => 'workflow.waiting_client',
                'У специалиста' => 'workflow.in_progress',
                'Закрыта' => 'workflow.closed',
            ]),
            Layout::accordion([
                'Фильтры задач' => [
                    Layout::rows([
                        Input::make('filter.focus')->type('hidden'),
                        Group::make([
                            Select::make('filter.project_id')->title('Проект')->empty('Все проекты')->options($projects),
                            Select::make('filter.workflow_status')->title('Статус')->empty('Все статусы')->options(TaskWorkflowStatus::options()),
                            Button::make('Показать')->method('applyFilters')->icon('bs.funnel'),
                            Link::make('Сбросить')->route($this->listRoute()),
                        ])->alignEnd(),
                    ]),
                    Layout::accordion([
                        'Дополнительные фильтры' => Layout::rows([
                            Select::make('filter.source')->title('Источник')->empty('Все')->options(ProjectTaskSource::options()),
                            Select::make('filter.status')->title('Статус источника')->empty('Все')->options(ProjectTaskStatus::options()),
                        ]),
                    ])->open([]),
                ],
            ])->open(collect(['project_id', 'workflow_status', 'source', 'status'])->contains(fn ($key) => filled(request()->input('filter.'.$key))) ? ['Фильтры задач'] : []),
            ProjectTaskListLayout::class,
        ];
    }

    protected function listRoute(): string
    {
        return 'platform.tasks';
    }

    public function applyFilters(Request $request)
    {
        return redirect()->route($this->listRoute(), [
            'filter' => array_merge(['focus' => data_get($request->query(), 'filter.focus', 'all')], (array) $request->input('filter', [])),
        ]);
    }
}
