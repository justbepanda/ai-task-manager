<div class="table-rich">
    <a class="table-title" href="{{ route('platform.manager-actions.view',$action) }}">{{ $action->action_type->label() }}@if($action->message?->subject) · {{ $action->message->subject }}@endif</a>
    <div class="table-prose">{{ \Illuminate\Support\Str::limit($action->event?->summary ?: $action->reason ?: $action->message?->ai_summary ?: 'Без пояснения',400) }}</div>
    <div class="admin-tags">
        {!! \App\Support\AdminTag::make('Статус',$action->status->label(),null,$action->status->value==='pending'?'orange':'neutral') !!}
        {!! \App\Support\AdminTag::make('Проект',$action->project?->name ?? '—',$action->project?route('platform.projects.edit',$action->project):null,'blue') !!}
        @if($action->message_id){!! \App\Support\AdminTag::make('Сообщение','#'.$action->message_id,route('platform.messages.view',$action->message_id),'green') !!}@endif
        @if($action->event){!! \App\Support\AdminTag::make('Событие',$action->event->type->label(),$action->message_id?route('platform.messages.view',$action->message_id):null,'purple') !!}@endif
        {!! \App\Support\AdminTag::make('Создано',$action->created_at?->format('d.m.Y H:i') ?? '—') !!}
    </div>
</div>
