<?php

declare(strict_types=1);

namespace App\Orchid\Layouts\ManagerAction;

use App\Models\ManagerAction;
use Orchid\Screen\Actions\Link;
use Orchid\Screen\Layouts\Table;
use Orchid\Screen\TD;

class ManagerActionListLayout extends Table
{
    protected $target = 'actions';

    public function __construct(?string $target = null)
    {
        if ($target !== null) {
            $this->target = $target;
        }
    }

    protected function columns(): iterable
    {
        return [
            TD::make('id', 'ID')->width('70')->render(fn (ManagerAction $action) => Link::make((string) $action->id)->route('platform.manager-actions.view', $action)),
            TD::make('context', 'Действие и контекст')->render(fn (ManagerAction $action) => view('orchid.workspace.action-row', ['action' => $action])),
        ];
    }
}
