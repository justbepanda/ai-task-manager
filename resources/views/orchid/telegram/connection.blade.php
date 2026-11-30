<div class="bg-white rounded shadow-sm p-4 mb-3">
<h3>Подключение Telegram</h3>
<p>Укажите API ID и API hash, сохраните параметры, затем введите номер телефона и запросите код. Подтвердите код из Telegram. Если включена двухэтапная аутентификация, подтвердите пароль.</p>
<p class="mb-0">После входа добавьте рабочие чаты ниже. Приём новых сообщений требует запущенного сервиса Telegram. Историю можно загрузить кнопкой напротив подключённого чата. Содержимое файлов пока не импортируется.</p>
</div>

<script>
if (!window.telegramCodeStatusListener) {
    window.telegramCodeStatusListener = true;
    document.addEventListener('submit', function (event) {
        const button = event.submitter;
        if (!button || !(button.getAttribute('formaction') || '').includes('sendCode')) return;
        const status = document.getElementById('telegram-code-status');
        if (status) {
            status.classList.remove('text-danger', 'text-success');
            status.textContent = 'Запрашиваем код у Telegram… Дождитесь результата. Если страница сообщит об истечении времени ожидания, запрос не подтверждён — обновите страницу.';
        }
    }, true);
}
</script>
