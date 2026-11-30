<?php

declare(strict_types=1);

namespace App\Orchid\Layouts\Event;

use App\Models\Event;
use Orchid\Screen\Actions\Link;
use Orchid\Screen\Layouts\Table;
use Orchid\Screen\TD;

class EventListLayout extends Table
{
    protected $target = 'events';

    public function __construct(?string $target = null)
    {
        if ($target !== null) {
            $this->target = $target;
        }
    }

    protected function columns(): iterable
    {
        return [
            TD::make('id', 'ID')->width('70')->render(fn (Event $event) => Link::make((string) $event->id)->route('platform.events.view', $event)),
            TD::make('context', 'Событие и контекст')->render(fn (Event $event) => view('orchid.workspace.event-row', ['event' => $event])),
        ];
    }
}
