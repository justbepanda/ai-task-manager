<?php

declare(strict_types=1);

namespace App\Orchid\Screens\Project;

use App\Models\Project;
use App\Orchid\Layouts\Project\ProjectListLayout;
use Orchid\Screen\Actions\Link;
use Orchid\Screen\Screen;

class ProjectListScreen extends Screen
{
    public function query(): iterable
    {
        return [
            'projects' => Project::query()
                ->with(['instruction', 'matchingRule', 'tasks.managerExecutor'])
                ->withCount(['messages', 'tasks',
                    'tasks as needs_reply_count' => fn ($q) => $q->where('workflow_status', 'needs_reply'),
                    'tasks as needs_testing_count' => fn ($q) => $q->where('workflow_status', 'needs_testing'),
                ])
                ->latest('id')
                ->paginate(),
        ];
    }

    public function name(): ?string
    {
        return 'Проекты';
    }

    public function description(): ?string
    {
        return 'Состояние проектов: где нужно ответить, что проверить и кто ведёт задачи.';
    }

    public function commandBar(): iterable
    {
        return [
            Link::make('Создать')
                ->icon('bs.plus-circle')
                ->route('platform.projects.create'),
        ];
    }

    public function layout(): iterable
    {
        return [
            ProjectListLayout::class,
        ];
    }
}
