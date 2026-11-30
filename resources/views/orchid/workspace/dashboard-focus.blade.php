@php
$focus = $filter['focus'] ?? 'attention';
$base = $filter;
unset($base['workflow_status']);
@endphp
<section class="dashboard-focus mb-3" aria-label="Режим рабочего обзора">
    <div class="d-flex gap-2 flex-wrap mb-2">
        @foreach(['attention'=>'Требует внимания', 'all'=>'Все задачи', 'unassigned'=>'Без проекта'] as $key=>$label)
            <a class="btn {{ $focus === $key ? 'btn-primary' : 'btn-light' }}" @if($focus === $key) aria-current="page" @endif href="{{ route('platform.main',['filter'=>array_merge($base,['focus'=>$key],$key==='unassigned'?['project_id'=>'none']:[])]) }}">{{ $label }}</a>
        @endforeach
    </div>
    <div class="text-muted small">
        @if($focus === 'attention') Здесь задачи, где нужно ответить, протестировать результат или рассмотреть предложение помощника.
        @elseif($focus === 'unassigned') Активные задачи, которым ещё не назначен проект.
        @else Все задачи с учётом выбранных фильтров. @endif
    </div>
</section>
