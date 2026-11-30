<?php

declare(strict_types=1);

namespace App\Orchid\Layouts\Project;

use App\Models\Project;
use Orchid\Screen\Layouts\Table;
use Orchid\Screen\TD;

class ProjectListLayout extends Table
{
    protected $target = 'projects';

    protected function columns(): iterable
    {
        return [
            TD::make('name', 'Проект и задачи')->sort()->render(fn (Project $project) => view('orchid.workspace.project-row', ['project' => $project])),
        ];
    }
}
