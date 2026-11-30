@php
$messageUrl = $event->message_id ? route('platform.messages.view', $event->message_id) : route('platform.events.view',$event);
@endphp
<div class="table-rich">
    <a class="table-title" href="{{ $messageUrl }}">{{ $event->type?->label() ?? 'Событие' }}</a>
    <div class="table-prose">{{ $event->summary ?: 'Без описания' }}</div>
    <div class="admin-tags">
        {!! \App\Support\AdminTag::make('Проект',$event->project?->name ?? '—',$event->project ? route('platform.projects.edit',$event->project):null,'blue') !!}
        @if($event->message_id){!! \App\Support\AdminTag::make('Сообщение','#'.$event->message_id,$messageUrl,'green') !!}@endif
        {!! \App\Support\AdminTag::make('Уверенность',$event->confidence !== null ? (string)$event->confidence:'—') !!}
        {!! \App\Support\AdminTag::make('Создано',$event->created_at?->format('d.m.Y H:i') ?? '—') !!}
        {!! \App\Support\AdminTag::make('Применено',$event->applied_at?->format('d.m.Y H:i') ?? '—') !!}
    </div>
</div>
