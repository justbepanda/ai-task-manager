@php
$managers = $project->relationLoaded('tasks') ? $project->tasks->pluck('managerExecutor')->filter()->unique('id') : $project->taskManagers();
@endphp
<div class="table-rich">
    <a class="table-title" href="{{ route('platform.projects.edit',$project) }}">{{ $project->name }}</a>
    <div class="admin-tags">
        {!! \App\Support\AdminTag::make('Нужно ответить',(string)$project->needs_reply_count,route('platform.tasks',['filter'=>['project_id'=>$project->id,'workflow_status'=>'needs_reply']]),'orange') !!}
        {!! \App\Support\AdminTag::make('Проверить',(string)$project->needs_testing_count,route('platform.tasks',['filter'=>['project_id'=>$project->id,'workflow_status'=>'needs_testing']]),'purple') !!}
        {!! \App\Support\AdminTag::make('Всего задач',(string)$project->tasks_count,route('platform.tasks',['filter'=>['project_id'=>$project->id]])) !!}
        {!! \App\Support\AdminTag::make('Статус',$project->status->label(),null,'green') !!}
        @foreach($managers as $manager){!! \App\Support\AdminTag::make('Менеджер',$manager->fullName(),route('platform.executors.edit',$manager),'blue') !!}@endforeach
        {!! \App\Support\AdminTag::make('Сообщений',(string)$project->messages_count,route('platform.messages',['filter'=>['project_id'=>$project->id]])) !!}
        {!! \App\Support\AdminTag::make('Обновлён',$project->updated_at?->format('d.m.Y H:i') ?? '—') !!}
    </div>
</div>
