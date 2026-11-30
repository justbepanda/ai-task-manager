@if($sourceMessage)
<section class="mw-panel" aria-label="Контекст сообщения">
    <div class="mw-heading"><h2>Исходное сообщение</h2><a class="mw-link" href="{{ route('platform.messages.view',$sourceMessage) }}">Открыть сообщение →</a></div>
    <div class="mw-muted">{{ $sourceMessage->sender }} · {{ $sourceMessage->received_at?->format('d.m.Y H:i') }}</div>
    <p class="mt-2"><strong>{{ $sourceMessage->subject ?: 'Без темы' }}</strong></p>
    <details><summary>Прочитать полный текст</summary><div class="mw-body">{{ $sourceMessage->body }}</div></details>
</section>
@else
<section class="mw-panel"><div class="mw-muted">Исходное сообщение недоступно. Ориентируйтесь на описание действия и задачу.</div></section>
@endif
