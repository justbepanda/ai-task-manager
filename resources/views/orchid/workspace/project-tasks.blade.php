<section id="project-tasks" class="mw-panel" aria-label="Задачи проекта">
    <div class="mw-heading"><h2>Задачи проекта <span class="mw-muted">· {{ $tasks->total() }}</span></h2><a class="mw-link" href="{{ route('platform.tasks', ['filter' => ['project_id' => $project->id]]) }}">Все задачи и фильтры →</a></div>
    <p class="mw-muted">Сначала активные задачи с действиями для вас, затем — ответ, тестирование и ожидания. Закрытые задачи в конце.</p>
    @forelse($tasks as $item)
        <article class="mw-task">
            <div>
                <a class="mw-task-title" href="{{ route('platform.tasks.view', $item) }}">{{ $item->title ?: $item->displayLabel() }}</a>
                <div class="mw-task-meta mw-muted">
                    <span>Менеджер: {{ $item->managerExecutor?->fullName() ?? 'Не назначен' }}</span>
                    <span>Исполнители: {{ $item->executors->map(fn($person) => $person->fullName())->implode(', ') ?: 'Не назначены' }}</span>
                    <span>{{ $item->messages_count }} сообщений</span>
                </div>
            </div>
            <div class="mw-task-side">
                <span class="mw-badge mw-{{ $item->workflow_status?->value }}">{{ $item->workflow_status?->label() ?? $item->status->label() }}</span>
                @if($item->pending_actions_count)<div class="mt-2"><strong>{{ $item->pending_actions_count }} требуют решения</strong></div>@endif
                <div class="mw-muted mt-2">{{ $item->last_message_at?->format('d.m.Y H:i') ?? 'Пока без сообщений' }}</div>
            </div>
        </article>
    @empty
        <div class="mw-empty">В проекте пока нет задач. Создайте первую задачу кнопкой «Новая задача».</div>
    @endforelse
    <div class="mw-nav">@include('orchid.workspace.pagination', ['paginator' => $tasks, 'section' => 'project-tasks'])</div>
</section>
