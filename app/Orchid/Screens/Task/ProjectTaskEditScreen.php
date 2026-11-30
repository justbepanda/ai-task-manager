<?php

declare(strict_types=1);

namespace App\Orchid\Screens\Task;

use App\Domain\Tasks\ProjectTaskService;
use App\Enums\TaskWorkflowStatus;
use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Orchid\Screen\Actions\Button;
use Orchid\Screen\Actions\Link;
use Orchid\Screen\Fields\Input;
use Orchid\Screen\Fields\Select;
use Orchid\Screen\Screen;
use Orchid\Support\Color;
use Orchid\Support\Facades\Layout;
use Orchid\Support\Facades\Toast;

class ProjectTaskEditScreen extends Screen
{
    public function query(Request $request): iterable
    {
        return [
            'task' => [
                'title' => '',
                'project_id' => Project::query()->whereKey($request->integer('project_id'))->value('id'),
                'workflow_status' => TaskWorkflowStatus::NeedsReply->value,
            ],
        ];
    }

    public function name(): ?string
    {
        return 'Новая задача';
    }

    public function description(): ?string
    {
        return 'Ручная задача. Письма можно привязать с карточки письма.';
    }

    public function commandBar(): iterable
    {
        return [
            Link::make('К списку')->icon('bs.arrow-left')->route('platform.tasks'),
            Button::make('Создать')->icon('bs.check-circle')->method('save')->type(Color::PRIMARY),
        ];
    }

    public function layout(): iterable
    {
        return [
            Layout::rows([
                Input::make('task.title')->title('Название')->required(),
                Select::make('task.project_id')
                    ->title('Проект')
                    ->empty('Без проекта')
                    ->options(Project::query()->orderBy('name')->pluck('name', 'id')->all()),
                Select::make('task.workflow_status')
                    ->title('Статус')
                    ->options(TaskWorkflowStatus::options())
                    ->required(),
            ]),
        ];
    }

    public function save(Request $request, ProjectTaskService $tasks)
    {
        $validated = $request->validate([
            'task.title' => ['required', 'string', 'max:255'],
            'task.project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'task.workflow_status' => ['required', Rule::enum(TaskWorkflowStatus::class)],
        ]);

        $data = $validated['task'];
        $projectId = isset($data['project_id']) && $data['project_id'] !== ''
            ? (int) $data['project_id']
            : null;

        $task = $tasks->createManual(
            $projectId,
            $data['title'],
            TaskWorkflowStatus::from($data['workflow_status']),
        );

        Toast::info('Задача создана.');

        return redirect()->route('platform.tasks.view', $task);
    }
}
