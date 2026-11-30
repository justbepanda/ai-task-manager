@include('orchid.workspace.styles')
<section class="mw-panel" aria-label="Состояние проекта">
    <div class="mw-heading"><h2>Состояние проекта</h2><span class="mw-badge">{{ $project->status?->label() }}</span></div>
    @if($project->last_summary)
        <div class="mw-muted">Последнее обновление</div><p class="mw-summary">{{ \Illuminate\Support\Str::limit($project->last_summary, 500) }}</p>
    @elseif($project->description)
        <p class="mw-summary">{{ $project->description }}</p>
    @else
        <p class="mw-muted">Общая сводка ещё не сформирована. Текущее состояние видно по задачам и действиям ниже.</p>
    @endif
    @if($project->last_event_at)<p class="mw-muted">Последнее событие · {{ $project->last_event_at->format('d.m.Y H:i') }}</p>@endif
    <div class="mw-grid">
        @foreach(collect(\App\Enums\TaskWorkflowStatus::cases())->sortBy(fn($status) => $status->sortOrder()) as $status)
            <a class="mw-stat" href="{{ route('platform.tasks', ['filter' => ['project_id' => $project->id, 'workflow_status' => $status->value]]) }}">
                <small>{{ $status->label() }}</small><strong>{{ $taskCounts[$status->value] ?? 0 }}</strong>
            </a>
        @endforeach
    </div>
</section>
