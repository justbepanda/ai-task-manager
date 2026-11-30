<section class="mw-panel" aria-label="Принятое решение">
    <div class="mw-heading"><h2>{{ $action->status === \App\Enums\ManagerActionStatus::Approved ? 'Решение подтверждено' : 'Результат' }}</h2></div>
    @if($action->status === \App\Enums\ManagerActionStatus::Approved)
        <p>После обработки задачи отметьте действие выполненным. Подтверждение здесь не отправляет ответ клиенту.</p>
    @elseif($action->status === \App\Enums\ManagerActionStatus::Completed)
        <p>Действие выполнено.</p>
    @elseif($action->status === \App\Enums\ManagerActionStatus::Rejected)
        <p>Предложение отклонено.</p>
    @endif
    @if(in_array($action->status,[\App\Enums\ManagerActionStatus::Approved,\App\Enums\ManagerActionStatus::Completed],true) && filled($action->final_reply ?: $action->draft_reply))
        <h3 class="h6">{{ $action->final_reply ? 'Согласованный ответ' : 'Сохранённый текст ответа' }}</h3><div class="mw-body">{{ $action->final_reply ?: $action->draft_reply }}</div>
    @endif
    @if($action->status !== \App\Enums\ManagerActionStatus::Approved && filled($action->manager_notes))
        <h3 class="h6 mt-3">Ваша заметка</h3><p class="mw-summary">{{ $action->manager_notes }}</p>
    @endif
    @if($action->decided_at)<p class="mw-muted mt-3">{{ $action->decided_at->format('d.m.Y H:i') }}</p>@endif
    @if(in_array($action->status,[\App\Enums\ManagerActionStatus::Completed,\App\Enums\ManagerActionStatus::Rejected],true) && $nextAction)
        <a class="mw-link" href="{{ route('platform.manager-actions.view',$nextAction) }}">Следующее ожидающее действие →</a>
    @endif
</section>
