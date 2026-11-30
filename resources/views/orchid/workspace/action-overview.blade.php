@include('orchid.workspace.styles')
@php
$task=$sourceMessage?->projectTask;
$editable=in_array($action->status,[\App\Enums\ManagerActionStatus::Pending,\App\Enums\ManagerActionStatus::Edited],true);
$statusClass=match($action->status) {\App\Enums\ManagerActionStatus::Rejected=>'mw-closed',\App\Enums\ManagerActionStatus::Approved=>'mw-waiting_client',\App\Enums\ManagerActionStatus::Completed=>'mw-in_progress',default=>'mw-needs_reply'};
@endphp
<section class="mw-panel" aria-label="Суть действия">
    <div class="mw-heading">
        <h2>{{ $editable ? 'Что требует вашего решения' : 'Состояние действия' }}</h2>
        <span class="mw-badge {{ $statusClass }}">{{ $action->status->label() }}</span>
    </div>
    <div class="admin-tags mb-3">
        {!! \App\Support\AdminTag::make('Проект',$action->project?->name ?? 'Не назначен',$action->project?route('platform.projects.edit',$action->project):null,'blue') !!}
        @if($task){!! \App\Support\AdminTag::make('Задача',$task->displayLabel(),route('platform.tasks.view',$task),'green') !!}@endif
        @if($task?->managerExecutor){!! \App\Support\AdminTag::make('Менеджер',$task->managerExecutor->fullName()) !!}@endif
        @if($sourceMessage?->received_at){!! \App\Support\AdminTag::make('Сообщение',$sourceMessage->received_at->format('d.m.Y H:i'),route('platform.messages.view',$sourceMessage),'neutral') !!}@endif
    </div>
    <p class="mw-summary">{{ $action->event?->summary ?: $sourceMessage?->ai_summary ?: $action->reason ?: 'Проверьте связанное сообщение и примите решение.' }}</p>
    @if($action->reason)
        <div class="mw-muted">Почему нужно ваше внимание</div>
        <p class="mw-summary">{{ $action->reason }}</p>
    @endif
    @if($task)
        <a class="mw-link" href="{{ route('platform.tasks.view',$task) }}#task-history">Открыть задачу и общую переписку →</a>
    @endif
</section>
