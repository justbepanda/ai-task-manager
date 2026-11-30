<?php

declare(strict_types=1);

namespace App\Orchid\Layouts\Task;

use App\Models\ProjectTask;
use Orchid\Screen\Layouts\Table;
use Orchid\Screen\TD;

class ProjectTaskListLayout extends Table
{
    protected $target = 'tasks';

    protected function columns(): iterable
    {
        return [
            TD::make('task', 'Задача и контекст')->render(fn (ProjectTask $task) => view('orchid.workspace.task-row', compact('task'))),
        ];
    }
}
