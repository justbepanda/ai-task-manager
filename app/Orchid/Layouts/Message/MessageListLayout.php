<?php

declare(strict_types=1);

namespace App\Orchid\Layouts\Message;

use App\Models\Message;
use App\Support\AdminTag;
use Illuminate\Support\Str;
use Orchid\Screen\Layouts\Table;
use Orchid\Screen\TD;

class MessageListLayout extends Table
{
    protected $target = 'messages';

    protected function columns(): iterable
    {
        return [
            TD::make('id', 'ID')
                ->width('70')
                ->cantHide()
                ->style('vertical-align: top')
                ->render(fn (Message $message) => '<a href="'.e(route('platform.messages.view', $message)).'">'
                    .e((string) $message->id)
                    .'</a>'),
            TD::make('sender', 'Отправитель')
                ->width('240')
                ->style('vertical-align: top')
                ->render(fn (Message $message) => '<div class="table-token">'
                    .e((string) $message->sender)
                    .'</div>'),
            TD::make('subject', 'Тема')
                ->style('vertical-align: top')
                ->render(fn (Message $message) => $this->renderMessageCell($message)),
        ];
    }

    private function renderMessageCell(Message $message): string
    {
        $url = e(route('platform.messages.view', $message));
        $subject = e((string) ($message->subject ?: '—'));
        $date = e($message->received_at?->format('d.m.Y H:i') ?? '—');

        $summary = trim((string) ($message->ai_summary ?? ''));
        $summaryHtml = $summary !== ''
            ? e(Str::limit($summary, 220))
            : '<span class="text-muted">—</span>';

        return <<<HTML
<div class="table-rich" style="display:flex;flex-direction:column;gap:0.45rem;">
  <div style="display:flex;flex-wrap:wrap;align-items:baseline;gap:0.5rem;">
    <a class="table-title" title="{$subject}" href="{$url}">{$subject}</a>
    <span class="text-muted" style="font-size:0.85em;white-space:nowrap;">{$date}</span>
  </div>
  <div class="table-prose">{$summaryHtml}</div>
  <div class="admin-tags">{$this->metaTags($message)}</div>
</div>
HTML;
    }

    private function metaTags(Message $message): string
    {
        $tags = [];

        $tags[] = $this->metaPill('Классификация', $message->classification?->label() ?? '—');

        if ($message->project !== null) {
            $tags[] = $this->metaPill(
                'Проект',
                $message->project->name,
                route('platform.projects.edit', $message->project),
            );
        } else {
            $tags[] = $this->metaPill('Проект', '—');
        }

        if ($message->projectTask !== null) {
            $tags[] = $this->metaPill(
                'Задача',
                $message->projectTask->displayLabel(),
                route('platform.tasks.view', $message->projectTask),
            );
        } else {
            $tags[] = $this->metaPill('Задача', '—');
        }

        $tags[] = $this->metaPill(
            'Событие',
            $message->events->first()?->type->label() ?? '—',
            $message->events->isNotEmpty()
                ? route('platform.messages.view', $message)
                : null,
        );
        $tags[] = $this->metaPill(
            'Менеджер',
            $message->requires_manager === null
                ? '—'
                : ($message->requires_manager ? 'да' : 'нет'),
        );
        $tags[] = $this->metaPill('Статус', $message->processing_status->label());
        $tags[] = $this->metaPill(
            'Уверенность',
            $message->ai_confidence !== null
                ? (string) $message->ai_confidence
                : '—',
        );

        return implode('', $tags);
    }

    private function metaPill(string $label, string $value, ?string $url = null): string
    {
        $tone = match ($label) {
            'Классификация' => 'purple',
            'Проект' => 'blue',
            'Задача' => 'green',
            'Событие' => 'blue',
            'Менеджер' => $value === 'да' ? 'orange' : 'neutral',
            default => 'neutral',
        };

        return AdminTag::make($label, $value, $url, $tone);
    }
}
