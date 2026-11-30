<?php

declare(strict_types=1);

namespace App\Orchid\Screens\Task;

use App\Domain\Tasks\ProjectTaskPeopleService;
use App\Domain\Tasks\ProjectTaskService;
use App\Enums\ManagerActionStatus;
use App\Enums\TaskWorkflowStatus;
use App\Models\Executor;
use App\Models\ManagerAction;
use App\Models\Message;
use App\Models\ProjectTask;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Orchid\Screen\Actions\Button;
use Orchid\Screen\Actions\Link;
use Orchid\Screen\Fields\Select;
use Orchid\Screen\Screen;
use Orchid\Screen\Sight;
use Orchid\Support\Facades\Layout;
use Orchid\Support\Facades\Toast;

class ProjectTaskViewScreen extends Screen
{
    public ?ProjectTask $task = null;

    public function query(ProjectTask $task): iterable
    {
        $task->load(['project', 'managerExecutor', 'executors']);
        $task->loadCount('messages');
        $this->task = $task;

        return [
            'task' => $task,
            'latestMessage' => $task->messages()->orderByDesc('received_at')->orderByDesc('id')->first(),
            'people' => [
                'manager_executor_id' => $task->manager_executor_id,
                'executor_ids' => $task->executors->pluck('id')->all(),
            ],
            'workflow' => [
                'status' => $task->workflow_status?->value,
            ],
            'pendingActions' => ManagerAction::query()
                ->with(['project', 'message.projectTask', 'event'])
                ->where('status', ManagerActionStatus::Pending)
                ->whereHas('message', fn ($query) => $query->where('project_task_id', $task->id))
                ->latest()->paginate(3, ['*'], 'actions_page')->withQueryString(),
            'messages' => Message::query()
                ->where('project_task_id', $task->id)
                ->orderByDesc('received_at')->orderByDesc('id')->paginate(30)->withQueryString(),
        ];
    }

    public function name(): ?string
    {
        return $this->task?->displayLabel() ?? 'Задача';
    }

    public function description(): ?string
    {
        return 'Статус, следующее действие и общая история переписки.';
    }

    public function commandBar(): iterable
    {
        $items = [
            Link::make('К списку')
                ->icon('bs.arrow-left')
                ->route('platform.tasks'),
            Link::make('Все сообщения')
                ->icon('bs.inbox')
                ->route('platform.messages', [
                    'filter' => ['project_task_id' => $this->task?->id],
                ]),
        ];

        if ($this->task?->project !== null) {
            $items[] = Link::make('Проект')
                ->icon('bs.folder2')
                ->route('platform.projects.edit', $this->task->project);
        }

        return $items;
    }

    public function layout(): iterable
    {
        $executorOptions = Executor::query()
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get()
            ->mapWithKeys(static fn (Executor $e): array => [(string) $e->id => $e->fullName()])
            ->all();

        return [
            Layout::view('orchid.workspace.task-overview'),
            Layout::view('orchid.workspace.actions'),
            Layout::view('orchid.workspace.task-history'),
            Layout::accordion([
                'Менеджер и исполнители' => [
                    Layout::rows([
                        Select::make('people.manager_executor_id')
                            ->title('Менеджер задачи')
                            ->options($executorOptions)
                            ->empty('Не выбран')
                            ->help('Обычно «Автор» из Redmine.'),
                        Select::make('people.executor_ids')
                            ->title('Исполнители задачи')
                            ->options($executorOptions)
                            ->multiple()
                            ->help('Обычно «Назначена» из Redmine и другие исполнители.'),
                        Button::make('Сохранить людей')->method('savePeople'),
                    ])->title('Люди на задаче'),

                ],
                'Сведения об источнике и задаче' => [
                    Layout::legend('task', [
                        Sight::make('id', 'ID'),
                        Sight::make('source', 'Источник')
                            ->render(fn (ProjectTask $task) => e($task->source->label())),
                        Sight::make('external_key', 'Ключ'),
                        Sight::make('title', 'Название')
                            ->render(fn (ProjectTask $task) => e((string) ($task->title ?: '—'))),
                        Sight::make('workflow_status', 'Статус')
                            ->render(fn (ProjectTask $task) => e($task->workflow_status?->label() ?? '—')
                                .($task->workflow_locked ? ' (зафиксирован)' : '')),
                        Sight::make('status', 'Статус источника')
                            ->render(fn (ProjectTask $task) => e($task->status->label())),
                        Sight::make('project', 'Проект')
                            ->render(function (ProjectTask $task) {
                                if ($task->project === null) {
                                    return '—';
                                }

                                return Link::make($task->project->name)
                                    ->route('platform.projects.edit', $task->project);
                            }),
                        Sight::make('manager', 'Менеджер')
                            ->render(fn (ProjectTask $task) => $task->managerExecutor === null
                                ? '—'
                                : Link::make($task->managerExecutor->fullName())
                                    ->route('platform.executors.edit', $task->managerExecutor)),
                        Sight::make('executors', 'Исполнители')
                            ->render(function (ProjectTask $task) {
                                if ($task->executors->isEmpty()) {
                                    return '—';
                                }

                                return $task->executors->map(static function (Executor $e): string {
                                    return '<a href="'.e(route('platform.executors.edit', $e)).'">'
                                        .e($e->fullName()).'</a>';
                                })->implode(', ');
                            }),
                        Sight::make('messages_count', 'Писем')
                            ->render(fn (ProjectTask $task) => e((string) ($task->messages_count ?? 0))),
                        Sight::make('last_message_at', 'Последнее письмо')
                            ->render(fn (ProjectTask $task) => e($task->last_message_at?->format('d.m.Y H:i') ?? '—')),
                    ])->title('Задача'),

                ],
            ])->open([]),
        ];
    }

    public function changeStatus(Request $request, ProjectTask $task, ProjectTaskService $tasks)
    {
        $validated = $request->validate(['status' => ['required', Rule::enum(TaskWorkflowStatus::class)]]);
        $tasks->setWorkflow($task, TaskWorkflowStatus::from($validated['status']));
        Toast::info('Статус задачи сохранён.');

        return redirect()->route('platform.tasks.view', $task);
    }

    public function saveWorkflow(Request $request, ProjectTask $task, ProjectTaskService $tasks)
    {
        $validated = $request->validate([
            'workflow.status' => ['required', 'string', Rule::enum(TaskWorkflowStatus::class)],
        ]);

        $tasks->setWorkflow($task, TaskWorkflowStatus::from($validated['workflow']['status']));
        Toast::info('Статус задачи сохранён.');

        return redirect()->route('platform.tasks.view', $task);
    }

    public function savePeople(Request $request, ProjectTask $task, ProjectTaskPeopleService $service)
    {
        $validated = $request->validate([
            'people.manager_executor_id' => ['nullable', 'integer', 'exists:executors,id'],
            'people.executor_ids' => ['nullable', 'array'],
            'people.executor_ids.*' => ['integer', 'exists:executors,id'],
        ]);

        $people = $validated['people'] ?? [];
        $managerId = isset($people['manager_executor_id']) && $people['manager_executor_id'] !== ''
            ? (int) $people['manager_executor_id']
            : null;

        $service->update(
            $task,
            $managerId,
            is_array($people['executor_ids'] ?? null) ? $people['executor_ids'] : [],
        );

        Toast::info('Менеджер и исполнители задачи сохранены.');

        return redirect()->route('platform.tasks.view', $task);
    }
}
