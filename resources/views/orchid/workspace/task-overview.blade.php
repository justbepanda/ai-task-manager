@include('orchid.workspace.styles')
<section class="mw-panel" aria-label="Состояние задачи">
    <div class="mw-heading">
        <span class="mw-badge mw-{{ $task->workflow_status?->value }}">{{ $task->workflow_status?->label() ?? 'Статус не определён' }}</span>
        @if($task->project)<a class="mw-link" href="{{ route('platform.projects.edit', $task->project) }}">{{ $task->project->name }} →</a>@else<span class="mw-muted">Проект не назначен</span>@endif
    </div>
    <div class="mw-context">
        <span>Менеджер: <strong>{{ $task->managerExecutor?->fullName() ?? 'Не назначен' }}</strong></span>
        <span>Исполнители: <strong>{{ $task->executors->map(fn($person) => $person->fullName())->implode(', ') ?: 'Не назначены' }}</strong></span>
    </div>
    <h2>Последнее по задаче</h2>
    <p class="mw-summary mt-2">{{ $latestMessage?->ai_summary ?: ($latestMessage ? \Illuminate\Support\Str::limit(strip_tags((string)$latestMessage->body), 350) : 'Сообщений пока нет. Можно назначить ответственных и выбрать статус задачи.') }}</p>
    <div class="mw-muted">{{ $task->messages_count }} сообщений @if($latestMessage) · Обновление {{ $latestMessage->received_at?->format('d.m.Y H:i') }} @endif @if($task->workflow_locked) · Статус выбран вручную @endif</div>
    <div class="mw-workflow">
        <div class="mw-muted mb-2">Сменить статус</div>
        <div class="mw-workflow-buttons">
        @foreach(collect(\App\Enums\TaskWorkflowStatus::cases())->sortBy(fn($status) => $status->sortOrder()) as $status)
            {!! \Orchid\Screen\Actions\Button::make($status->label())->method('changeStatus', ['status' => $status->value])->class('btn btn-sm btn-outline-secondary')->disabled($task->workflow_status === $status && $task->workflow_locked) !!}
        @endforeach
        </div>
    </div>
</section>
