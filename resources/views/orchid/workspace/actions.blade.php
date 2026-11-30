<section id="manager-actions" class="mw-panel" aria-label="Действия менеджера">
    <div class="mw-heading"><h2>Ваши следующие действия</h2><span class="mw-muted">Ожидают решения: {{ $pendingActions->total() }}</span></div>
    @forelse($pendingActions as $action)
        <article class="mw-action">
            <div class="mw-heading" style="margin-bottom:6px">
                <strong>{{ $action->action_type->label() }}</strong>
                <a href="{{ route('platform.manager-actions.view', $action) }}">Рассмотреть действие →</a>
            </div>
            @if($action->message?->projectTask)
                <a class="mw-link" href="{{ route('platform.tasks.view', $action->message->projectTask) }}">{{ $action->message->projectTask->title ?: $action->message->projectTask->displayLabel() }}</a>
            @endif
            <p>{{ \Illuminate\Support\Str::limit($action->event?->summary ?: $action->message?->ai_summary ?: $action->reason ?: 'Откройте действие и проверьте контекст.', 350) }}</p>
            @if($action->message?->received_at)<div class="mw-muted">{{ $action->message->received_at->format('d.m.Y H:i') }}</div>@endif
            @if($action->reason)<details><summary>Почему нужно ваше решение</summary><div class="mw-body">{{ $action->reason }}</div></details>@endif
            @if($action->draft_reply)<details><summary>Предложенный ответ</summary><div class="mw-body">{{ $action->draft_reply }}</div></details>@endif
        </article>
    @empty
        <div class="mw-empty">Сейчас нет предложений, ожидающих вашего решения. Статусы задач и переписка доступны ниже.</div>
    @endforelse
    <div class="mw-nav">@include('orchid.workspace.pagination', ['paginator' => $pendingActions, 'section' => 'manager-actions'])</div>
</section>
