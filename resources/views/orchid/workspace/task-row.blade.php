@php
    $tone = match($task->workflow_status?->value) {'needs_reply'=>'orange','needs_testing'=>'purple','waiting_client'=>'blue','in_progress'=>'green', default=>'neutral'};
@endphp
<div class="table-rich">
    <a class="table-title" title="{{ $task->displayLabel() }}" href="{{ route('platform.tasks.view', $task) }}">{{ $task->displayLabel() }}</a>
    @if($task->latestMessage?->ai_summary)<div class="table-prose">{{ \Illuminate\Support\Str::limit($task->latestMessage->ai_summary, 240) }}</div>@endif
    <div class="admin-tags">
        {!! \App\Support\AdminTag::make('Статус', $task->workflow_status?->label() ?? 'Не определён', null, $tone) !!}
        {!! \App\Support\AdminTag::make('Проект', $task->project?->name ?? 'Не назначен', $task->project ? route('platform.projects.edit',$task->project) : null, 'blue') !!}
        {!! \App\Support\AdminTag::make('Менеджер', $task->managerExecutor?->fullName() ?? 'Не назначен') !!}
        @if($task->pending_actions_count){!! \App\Support\AdminTag::make('Решений ожидают', (string)$task->pending_actions_count, route('platform.tasks.view',$task).'#manager-actions', 'orange') !!}@endif
        {!! \App\Support\AdminTag::make('Обновление', $task->last_message_at?->format('d.m.Y H:i') ?? 'Нет сообщений') !!}
        {!! \App\Support\AdminTag::make('Источник', $task->source->label()) !!}
        {!! \App\Support\AdminTag::make('Сообщений', (string)$task->messages_count, route('platform.tasks.view',$task).'#task-history') !!}
    </div>
</div>
