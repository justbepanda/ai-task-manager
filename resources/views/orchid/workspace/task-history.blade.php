<section id="task-history" class="mw-panel" aria-label="История задачи">
    <div class="mw-heading"><h2>Общая история: почта и Telegram</h2><span class="mw-muted">Сначала новые · {{ $messages->total() }} сообщений</span></div>
    @forelse($messages as $message)
        <article class="mw-message">
            <header>
                <strong>{{ $message->sender ?: 'Отправитель не указан' }}</strong>
                <span class="mw-muted">{{ $message->source === \App\Enums\MailSource::Telegram ? 'Telegram' : 'Почта' }} · {{ ($message->metadata['outgoing'] ?? false) ? 'Исходящее' : 'Входящее' }} · {{ $message->received_at?->format('d.m.Y H:i') }}</span>
            </header>
            <a class="mw-link" href="{{ route('platform.messages.view', $message) }}">{{ $message->subject ?: 'Сообщение без темы' }}</a>
            <p class="mw-summary mt-2">{{ $message->ai_summary ?: \Illuminate\Support\Str::limit(strip_tags((string)$message->body), 300) }}</p>
            <details><summary>Полный текст сообщения</summary><div class="mw-body">{{ $message->body }}</div></details>
        </article>
    @empty
        <div class="mw-empty">Переписка ещё не привязана к этой задаче.</div>
    @endforelse
    <div class="mw-nav">@include('orchid.workspace.pagination', ['paginator' => $messages, 'section' => 'task-history'])</div>
</section>
