@php($status = session('telegram.code_status'))
<span id="telegram-code-status" role="status" aria-live="polite" class="d-block {{ ($status['type'] ?? '') === 'error' ? 'text-danger' : 'text-success' }}">{{ $status['message'] ?? 'Результат запроса кода появится здесь.' }}</span>
