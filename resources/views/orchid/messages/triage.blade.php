@if(($pendingDiscussionMessages ?? 0) > 0)
    <div class="alert alert-info" role="status">Помощник собирает обсуждения Telegram: {{ $pendingDiscussionMessages }} сообщений в обработке. Однозначные назначения появятся в задачах, вопросы для проверки — здесь. Обновите страницу немного позже.</div>
@endif
@forelse($chains as $chain)
    @php($message = $chain['message'])
    <section class="bg-white rounded shadow-sm p-4 mb-3" data-triage-chain>
        <h3><a href="{{ route('platform.messages.view', $message) }}">{{ $message->source === \App\Enums\MailSource::Telegram ? ($message->conversation?->subject ?: $message->subject) : ($message->subject ?: 'Без темы') }}</a></h3>
        <p>{{ $chain['count'] }} сообщений · {{ $message->sender }} · {{ $message->received_at?->format('d.m.Y H:i') }}</p>
        @if($message->metadata['discussion_reason'] ?? null)<p class="text-muted">{{ $message->metadata['discussion_reason'] }}</p>@endif
        @if($message->ai_summary)<p>{{ $message->ai_summary }}</p>@endif
        <div class="row">
            <div class="col-md-6 mb-3">
                <label for="project-{{ $message->id }}">Проект</label>
                <select class="form-select" id="project-{{ $message->id }}" name="assignments[{{ $message->id }}][project_id]" data-chain-project>
                    <option value="">Выберите проект</option>
                    @foreach($projects as $project)
                        <option value="{{ $project->id }}" @selected($project->id == $chain['suggested_project_id'])>{{ $project->name }}</option>
                    @endforeach
                </select>
                @if($chain['suggested_project_id'])<small class="text-muted">Предложение по текущим правилам и контексту — проверьте перед назначением.</small>@endif
            </div>
            <div class="col-md-6 mb-3">
                <label for="task-{{ $message->id }}">Задача</label>
                <select class="form-select" id="task-{{ $message->id }}" name="assignments[{{ $message->id }}][task_id]" data-chain-task>
                    <option value="">Создать новую задачу</option>
                    @foreach($tasks as $task)
                        <option value="{{ $task->id }}" data-project="{{ $task->project_id }}">{{ $task->displayLabel() }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <label for="title-{{ $message->id }}">Название новой задачи (если нужна новая)</label>
        <input id="title-{{ $message->id }}" class="form-control mb-3" name="assignments[{{ $message->id }}][title]" maxlength="255" placeholder="Будет использована тема цепочки">
        {!! \Orchid\Screen\Actions\Button::make('Назначить всю цепочку')->method('assignChain', ['message_id' => $message->id])->icon('bs.check-circle') !!}
    </section>
@empty
    <div class="bg-white rounded p-4">{{ ($pendingDiscussionMessages ?? 0) > 0 ? 'Сейчас нет обсуждений, требующих вашего решения.' : 'Всё разобрано. Новые цепочки, которым нужен проект или задача, появятся здесь.' }}</div>
@endforelse
{{ $chains->links() }}
<script>
(function () {
    function filterTasks(section) {
        const project = section.querySelector('[data-chain-project]').value;
        const select = section.querySelector('[data-chain-task]');
        for (const option of select.options) {
            if (!option.value) continue;
            option.hidden = option.disabled = option.dataset.project !== project;
            if (option.disabled && option.selected) select.value = '';
        }
    }
    document.querySelectorAll('[data-triage-chain]').forEach(filterTasks);
    if (!window.triageChangeListener) {
        window.triageChangeListener = true;
        document.addEventListener('change', function (event) {
            if (event.target.matches('[data-chain-project]')) filterTasks(event.target.closest('[data-triage-chain]'));
        });
    }
})();
</script>
