<?php

declare(strict_types=1);

namespace App\Orchid\Screens\Project;

use App\Domain\Projects\ProjectMemoryService;
use App\Domain\Projects\ProjectService;
use App\Enums\ManagerActionStatus;
use App\Enums\ProjectMemoryKind;
use App\Enums\ProjectStatus;
use App\Models\ClientCompany;
use App\Models\ClientContact;
use App\Models\Event;
use App\Models\Executor;
use App\Models\ManagerAction;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectMemoryFact;
use App\Models\ProjectTask;
use App\Orchid\Layouts\Project\ProjectEditLayout;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Orchid\Screen\Actions\Button;
use Orchid\Screen\Actions\Link;
use Orchid\Screen\Fields\Input;
use Orchid\Screen\Fields\Select;
use Orchid\Screen\Screen;
use Orchid\Screen\Sight;
use Orchid\Screen\TD;
use Orchid\Support\Color;
use Orchid\Support\Facades\Layout;
use Orchid\Support\Facades\Toast;

class ProjectEditScreen extends Screen
{
    public ?Project $project = null;

    public bool $hasAgentState = false;

    public function query(Project $project): iterable
    {
        $this->project = $project;
        $project->load(['instruction', 'matchingRule', 'clientCompanies', 'clientContacts.clientCompany']);

        $service = app(ProjectService::class);
        $rule = $project->matchingRule;

        if (! $project->exists) {
            $project->status = ProjectStatus::Active;
        }

        $project->setAttribute('instruction_body', $project->instruction?->body);
        $project->setAttribute('client_emails', $service->listToLines($rule?->client_emails));
        $project->setAttribute('staff_emails', $service->listToLines($rule?->staff_emails));
        $project->setAttribute('domains', $service->listToLines($rule?->domains));
        $project->setAttribute('subject_patterns', $service->listToLines($rule?->subject_patterns));
        $project->setAttribute('keywords', $service->listToLines($rule?->keywords));
        $project->setAttribute('technical_sources', $service->listToLines($rule?->technical_sources));
        $project->setAttribute('custom_rules', $service->listToLines($rule?->custom_rules));

        $agentState = is_array($project->agent_state) ? $project->agent_state : [];
        $this->hasAgentState = $agentState !== [];

        $taskCounts = $project->exists ? $project->tasks()->selectRaw('workflow_status, count(*) as total')->groupBy('workflow_status')->pluck('total', 'workflow_status') : collect();
        $actions = ManagerAction::query()->where('project_id', $project->id)->where('status', ManagerActionStatus::Pending);

        return [
            'taskCounts' => $taskCounts,
            'pendingActionCount' => $project->exists ? (clone $actions)->count() : 0,
            'pendingActions' => $project->exists ? $actions->with(['message.projectTask', 'event'])->latest()->paginate(3, ['*'], 'actions_page')->withQueryString() : collect(),
            'project' => $project,
            'clientCompanies' => $project->exists ? $project->clientCompanies : collect(),
            'clientContacts' => $project->exists ? $project->clientContacts : collect(),
            'taskManagers' => $project->exists ? $project->taskManagers() : collect(),
            'taskExecutors' => $project->exists ? $project->taskExecutors() : collect(),
            'messages' => $project->exists
                ? Message::query()->where('project_id', $project->id)->latest('received_at')->limit(20)->get()
                : collect(),
            'tasks' => $project->exists
                ? ProjectTask::query()
                    ->where('project_id', $project->id)
                    ->with(['managerExecutor', 'executors'])
                    ->withCount('messages')
                    ->withCount(['messages as pending_actions_count' => fn ($q) => $q->whereHas('managerActions', fn ($a) => $a->where('status', 'pending'))])
                    ->orderByRaw("case when workflow_status = 'closed' then 1 else 0 end")
                    ->orderByDesc('pending_actions_count')
                    ->orderByRaw("case workflow_status when 'needs_reply' then 1 when 'needs_testing' then 2 when 'waiting_client' then 3 when 'in_progress' then 4 else 5 end")
                    ->orderByDesc('last_message_at')
                    ->orderByDesc('id')
                    ->paginate(20, ['*'], 'tasks_page')->withQueryString()
                : collect(),
            'events' => $project->exists
                ? Event::query()->where('project_id', $project->id)->latest()->limit(20)->get()
                : collect(),
            'memoryFacts' => $project->exists
                ? $project->memoryFacts()->limit(30)->get()
                : collect(),
        ];
    }

    public function name(): ?string
    {
        return $this->project?->exists ? $this->project->name : 'Новый проект';
    }

    public function description(): ?string
    {
        return $this->project?->exists
            ? 'Состояние проекта, задачи и ваши следующие действия.'
            : 'Создание проекта с правилами сопоставления.';
    }

    public function commandBar(): iterable
    {
        return [
            Link::make('Все проекты')->icon('bs.arrow-left')->route('platform.projects'),
            Link::make('Новая задача')->icon('bs.plus-circle')->route('platform.tasks.create', ['project_id' => $this->project?->id])->canSee((bool) $this->project?->exists),
            Button::make('Создать проект')->method('save')->type(Color::PRIMARY)->canSee(! $this->project?->exists),
        ];
    }

    public function layout(): iterable
    {
        $projectExists = (bool) $this->project?->exists;
        $projectId = $this->project?->id;
        $firstCompany = $projectExists
            ? $this->project->clientCompanies->first()
            : null;

        if (! $projectExists) {
            return [Layout::block(ProjectEditLayout::class)->title('Новый проект')->vertical()];
        }

        return [
            Layout::view('orchid.workspace.project-overview'),
            Layout::view('orchid.workspace.actions'),
            Layout::view('orchid.workspace.project-tasks'),
            Layout::accordion([
                'Контекст и память проекта' => [...$this->agentStateLayout(), ...$this->memoryLayout(true)],
                'Контакты и команда' => [
                    Layout::block([
                        Layout::table('clientCompanies', [
                            TD::make('name', 'Клиент')
                                ->render(fn (ClientCompany $company) => Link::make($company->name)
                                    ->route('platform.client-companies.edit', $company)),
                        ]),
                    ])
                        ->title('Клиенты')
                        ->description('Компании-клиенты, связанные с проектом.')
                        ->vertical()
                        ->commands([
                            Link::make('Добавить клиента')
                                ->icon('bs.plus-circle')
                                ->href($projectExists
                                    ? route('platform.client-companies.create', ['project_id' => $projectId])
                                    : route('platform.client-companies.create'))
                                ->canSee($projectExists),
                        ]),

                    Layout::block([
                        Layout::table('clientContacts', [
                            TD::make('full_name', 'Контакт')
                                ->render(fn (ClientContact $contact) => Link::make($contact->fullName())
                                    ->route('platform.client-contacts.edit', $contact)),
                            TD::make('company', 'Клиент')
                                ->render(fn (ClientContact $contact) => e($contact->clientCompany?->name ?? '—')),
                            TD::make('position', 'Должность'),
                        ]),
                    ])
                        ->title('Контакты')
                        ->description($firstCompany === null
                            ? 'Сначала добавьте клиента проекта — затем можно создать контакт.'
                            : 'Контакты компаний, привязанные к проекту.')
                        ->vertical()
                        ->commands(array_values(array_filter([
                            $firstCompany === null
                                ? Link::make('Добавить клиента')
                                    ->icon('bs.plus-circle')
                                    ->href(route('platform.client-companies.create', ['project_id' => $projectId]))
                                    ->canSee($projectExists)
                                : Link::make('Добавить контакт')
                                    ->icon('bs.person-plus')
                                    ->href(route('platform.client-contacts.create', [
                                        'company' => $firstCompany,
                                        'project_id' => $projectId,
                                    ]))
                                    ->canSee($projectExists),
                        ]))),

                    Layout::block([
                        Layout::table('taskManagers', [
                            TD::make('full_name', 'Менеджер')
                                ->render(fn (Executor $executor) => Link::make($executor->fullName())
                                    ->route('platform.executors.edit', $executor)),
                            TD::make('position', 'Должность'),
                        ]),
                    ])
                        ->title('Менеджеры задач')
                        ->description('Собираются с задач проекта (поле «Автор» в Redmine / менеджер задачи). Назначаются на карточке задачи.')
                        ->vertical(),

                    Layout::block([
                        Layout::table('taskExecutors', [
                            TD::make('full_name', 'Исполнитель')
                                ->render(fn (Executor $executor) => Link::make($executor->fullName())
                                    ->route('platform.executors.edit', $executor)),
                            TD::make('position', 'Должность'),
                            TD::make('is_active', 'Активен')
                                ->render(fn (Executor $executor) => $executor->is_active ? 'Да' : 'Нет'),
                        ]),
                    ])
                        ->title('Исполнители задач')
                        ->description('Собираются с задач проекта. Назначаются на карточке задачи.')
                        ->vertical(),

                ],
                'Переписка и события' => [
                    Layout::block([
                        Layout::table('messages', [
                            TD::make('id', 'ID')->width('70')
                                ->render(fn (Message $m) => Link::make((string) $m->id)
                                    ->route('platform.messages.view', $m)),
                            TD::make('sender', 'Отправитель'),
                            TD::make('subject', 'Тема')
                                ->render(fn (Message $m) => Link::make(Str::limit((string) ($m->subject ?: '—'), 70))
                                    ->route('platform.messages.view', $m)),
                            TD::make('classification', 'Классификация')
                                ->render(fn (Message $m) => e($m->classification?->label() ?? '—')),
                            TD::make('open', '')
                                ->render(fn (Message $m) => Link::make('Открыть')->route('platform.messages.view', $m)),
                        ]),
                    ])
                        ->title('Связанные сообщения')
                        ->vertical()
                        ->commands([
                            Link::make('Все входящие')
                                ->icon('bs.inbox')
                                ->route('platform.messages', ['filter' => ['project_id' => $projectId]])
                                ->canSee($projectExists),
                        ]),

                    Layout::block([
                        Layout::table('events', [
                            TD::make('id', 'ID')->width('70')
                                ->render(function (Event $e) {
                                    if ($e->message_id === null) {
                                        return e((string) $e->id);
                                    }

                                    return Link::make((string) $e->id)
                                        ->route('platform.messages.view', $e->message_id);
                                }),
                            TD::make('type', 'Тип')->render(function (Event $e) {
                                $label = $e->type->label();
                                if ($e->message_id === null) {
                                    return e($label);
                                }

                                return Link::make($label)
                                    ->route('platform.messages.view', $e->message_id);
                            }),
                            TD::make('summary', 'Краткое описание')
                                ->render(function (Event $e) {
                                    $summary = Str::limit((string) ($e->summary ?: '—'), 80);
                                    if ($e->message_id === null) {
                                        return e($summary);
                                    }

                                    return Link::make($summary)
                                        ->route('platform.messages.view', $e->message_id);
                                }),
                            TD::make('confidence', 'Уверенность'),
                        ]),
                    ])
                        ->title('События проекта')
                        ->description('События создаются при обработке писем (Hermes).')
                        ->vertical(),
                ],
                'Настройки проекта' => [
                    Layout::block(ProjectEditLayout::class)
                        ->title('Основные данные и правила')
                        ->description('Инструкция AI и детерминированные правила хранятся отдельно.')
                        ->vertical(),

                    Layout::rows([
                        Button::make('Сохранить настройки')->method('save')->type(Color::PRIMARY),
                        Button::make('Удалить проект')->method('remove')->type(Color::DANGER)->confirm('Удалить проект?'),
                    ]),
                ],
            ])->open([]),
        ];
    }

    /**
     * @return list<\Orchid\Screen\Layout>
     */
    private function memoryLayout(bool $projectExists): array
    {
        if (! $projectExists) {
            return [];
        }

        return [
            Layout::block([
                Layout::rows([
                    Select::make('memory.kind')
                        ->title('Тип')
                        ->options(ProjectMemoryKind::options())
                        ->value(ProjectMemoryKind::Note->value),
                    Input::make('memory.body')
                        ->title('Факт')
                        ->help('Например: Инна из РБИ — основной ЛПР, отвечать сразу.'),
                ]),
                Layout::table('memoryFacts', [
                    TD::make('kind', 'Тип')
                        ->render(fn (ProjectMemoryFact $fact) => e($fact->kind->label())),
                    TD::make('body', 'Текст')
                        ->render(fn (ProjectMemoryFact $fact) => e($fact->body).($fact->pinned ? ' · закреплено' : '')),
                    TD::make('pin', '')
                        ->render(fn (ProjectMemoryFact $fact) => Button::make($fact->pinned ? 'Открепить' : 'Закрепить')
                            ->method('toggleMemoryPin', ['fact' => $fact->id])),
                    TD::make('delete', '')
                        ->render(fn (ProjectMemoryFact $fact) => Button::make('Удалить')
                            ->method('deleteMemory', ['fact' => $fact->id])
                            ->confirm('Удалить факт?')),
                ]),
            ])
                ->title('Память проекта')
                ->description('Устойчивые факты. Помощник видит их в следующих письмах и не затирает последним сообщением.')
                ->vertical()
                ->commands([
                    Button::make('Добавить факт')
                        ->icon('bs.plus')
                        ->method('addMemory'),
                ]),
        ];
    }

    public function addMemory(Request $request, Project $project, ProjectMemoryService $memory)
    {
        $validated = $request->validate([
            'memory.kind' => ['required', Rule::enum(ProjectMemoryKind::class)],
            'memory.body' => ['required', 'string', 'max:500'],
        ]);

        $fact = $memory->add(
            $project,
            ProjectMemoryKind::from($validated['memory']['kind']),
            $validated['memory']['body'],
            null,
            pinned: true,
        );

        Toast::info($fact === null ? 'Такой факт уже есть.' : 'Факт добавлен и закреплён.');

        return redirect()->route('platform.projects.edit', $project);
    }

    public function toggleMemoryPin(Request $request, Project $project)
    {
        $validated = $request->validate(['fact' => ['required', 'integer']]);
        $row = ProjectMemoryFact::query()->where('project_id', $project->id)->findOrFail($validated['fact']);
        $row->pinned = ! $row->pinned;
        $row->save();
        Toast::info($row->pinned ? 'Факт закреплён.' : 'Факт откреплён.');

        return redirect()->route('platform.projects.edit', $project);
    }

    public function deleteMemory(Request $request, Project $project)
    {
        $validated = $request->validate(['fact' => ['required', 'integer']]);
        ProjectMemoryFact::query()->where('project_id', $project->id)->findOrFail($validated['fact'])->delete();
        Toast::info('Факт удалён.');

        return redirect()->route('platform.projects.edit', $project);
    }

    /**
     * @return list<\Orchid\Screen\Layout>
     */
    private function agentStateLayout(): array
    {
        if (! $this->hasAgentState) {
            return [];
        }

        return [
            Layout::legend('project', [
                Sight::make('agent_topic', 'Тема')->render(function (Project $project): string {
                    $state = is_array($project->agent_state) ? $project->agent_state : [];

                    return e(trim((string) ($state['topic'] ?? '')) ?: '—');
                }),
                Sight::make('agent_waiting_for', 'Ожидаем')->render(function (Project $project): string {
                    $state = is_array($project->agent_state) ? $project->agent_state : [];

                    return e(trim((string) ($state['waiting_for'] ?? '')) ?: '—');
                }),
                Sight::make('agent_open_questions', 'Открытые вопросы')->render(function (Project $project): string {
                    $state = is_array($project->agent_state) ? $project->agent_state : [];
                    $open = $state['open_questions'] ?? [];
                    if (! is_array($open) || $open === []) {
                        return '—';
                    }

                    return e(implode('; ', array_map(static fn ($q) => (string) $q, $open)));
                }),
                Sight::make('agent_last_summary', 'Последнее summary')->render(function (Project $project): string {
                    $state = is_array($project->agent_state) ? $project->agent_state : [];

                    return e(trim((string) ($state['last_summary'] ?? '')) ?: '—');
                }),
            ])
                ->title('Память агента (проект)'),
        ];
    }

    public function save(Request $request, Project $project, ProjectService $projects)
    {
        $validated = $request->validate([
            'project.name' => ['required', 'string', 'max:255'],
            'project.description' => ['nullable', 'string'],
            'project.status' => ['required', Rule::enum(ProjectStatus::class)],
            'project.instruction_body' => ['nullable', 'string'],
            'project.client_emails' => ['nullable', 'string'],
            'project.staff_emails' => ['nullable', 'string'],
            'project.domains' => ['nullable', 'string'],
            'project.subject_patterns' => ['nullable', 'string'],
            'project.keywords' => ['nullable', 'string'],
            'project.technical_sources' => ['nullable', 'string'],
            'project.custom_rules' => ['nullable', 'string'],
        ]);

        $payload = $validated['project'];

        if ($project->exists) {
            $projects->update($project, $payload);
            Toast::info('Проект обновлён.');

            return redirect()->route('platform.projects.edit', $project);
        }

        $created = $projects->create($payload);
        Toast::info('Проект создан.');

        return redirect()->route('platform.projects.edit', $created);
    }

    public function remove(Project $project, ProjectService $projects)
    {
        if (! $project->exists) {
            return redirect()->route('platform.projects');
        }

        $projects->delete($project);
        Toast::info('Проект удалён.');

        return redirect()->route('platform.projects');
    }
}
