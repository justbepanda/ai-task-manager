<?php

declare(strict_types=1);

namespace App\Orchid\Screens\Telegram;

use App\Jobs\ImportTelegramHistoryJob;
use App\Models\Project;
use App\Models\TelegramChat;
use App\Telegram\TelegramAccount;
use App\Telegram\TelegramClock;
use App\Telegram\TelegramConnection;
use danog\MadelineProto\API;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Orchid\Screen\Actions\Button;
use Orchid\Screen\Fields\Input;
use Orchid\Screen\Fields\Select;
use Orchid\Screen\Screen;
use Orchid\Screen\TD;
use Orchid\Support\Facades\Layout;
use Orchid\Support\Facades\Toast;

class TelegramChatsScreen extends Screen
{
    public array $availableChats = [];

    public function query(Request $request): iterable
    {
        app(TelegramConnection::class)->load();
        $this->availableChats = $request->session()->get('telegram.dialogs', []);

        return ['connection' => [
            'api_id' => (int) config('telegram.owner_user_id') === $request->user()->id ? config('telegram.api_id') : null,
            'phone' => $request->session()->get('telegram.phone'),
        ], 'chats' => TelegramChat::query()->where('user_id', $request->user()->id)->with('project')->orderBy('title')->get()];
    }

    public function name(): ?string
    {
        return 'Telegram';
    }

    public function description(): ?string
    {
        return 'Личный аккаунт: читаются только выбранные рабочие чаты. Сообщения собираются в обсуждения и автоматически связываются с задачами. В «Разобрать» остаются неоднозначные случаи.';
    }

    public function commandBar(): iterable
    {
        return [];
    }

    public function layout(): iterable
    {
        return [
            Layout::view('orchid.telegram.connection'),
            Layout::rows([
                Input::make('connection.api_id')->title('API ID')->type('number')->help('Получите API ID и API hash на my.telegram.org/apps.'),
                Input::make('connection.api_hash')->title('API hash')->type('password')->autocomplete('off')
                    ->help(config('telegram.api_hash') ? 'API hash сохранён. Оставьте пустым, чтобы сохранить прежний.' : 'Введите API hash.'),
                Button::make('Сохранить параметры подключения')->method('saveConnection'),
                Input::make('connection.phone')->title('Телефон')->placeholder('+79991234567')->autocomplete('off')
                    ->help(view('orchid.telegram.phone-status')->render()),
                Button::make('Получить код Telegram')->method('sendCode'),
                Input::make('connection.code')->title('Код из Telegram')->autocomplete('off'),
                Button::make('Подтвердить код')->method('confirmCode'),
                Input::make('connection.password')->title('Пароль двухэтапной аутентификации')->type('password')->autocomplete('new-password'),
                Button::make('Подтвердить пароль 2FA')->method('confirmPassword'),
                Button::make('Проверить подключение')->method('checkConnection'),
            ])->title('Подключить личный аккаунт'),
            Layout::rows([
                Button::make('Загрузить чаты из Telegram')->icon('bs.arrow-clockwise')->method('loadChats'),
                Select::make('chat.selected_id')->title('Выберите чат')->empty('Сначала загрузите список чатов')
                    ->options($this->availableChats)->searchable(),
                Input::make('chat.chat_id')->title('Или ID чата вручную')
                    ->help('Необязательно, если чат выбран из списка.'),
                Input::make('chat.title')->title('Название при ручном вводе')->maxlength(255),
                Select::make('chat.project_id')->title('Проект')->empty('Определять по контексту')
                    ->options(Project::query()->orderBy('name')->pluck('name', 'id')->all()),
                Button::make('Подключить чат')->icon('bs.plus-circle')->method('saveChat'),
            ])->title('Добавить рабочий чат'),
            Layout::rows([
                Select::make('history.limit')->title('Количество последних сообщений')->options([50 => '50', 100 => '100'])->value(100)
                    ->help('Загрузка истории запускается кнопкой напротив подключённого чата. Сообщения будут проанализированы помощником.'),
            ]),
            Layout::table('chats', [
                TD::make('chat_id', 'ID'),
                TD::make('title', 'Чат'),
                TD::make('project', 'Проект')->render(fn (TelegramChat $chat) => e($chat->project?->name ?? 'По контексту')),
                TD::make('is_active', 'Приём')->render(fn (TelegramChat $chat) => $chat->is_active ? 'Включён' : 'Остановлен'),
                TD::make('history', 'История')->render(fn (TelegramChat $chat) => Button::make('Загрузить историю')->method('loadHistory', ['chatId' => $chat->id])->render()
                    .'<div class="small mt-2" role="status">'.e(Cache::get(ImportTelegramHistoryJob::statusKey($chat->id), 'Ещё не загружалась.')).'</div>'),
                TD::make('toggle', '')->render(fn (TelegramChat $chat) => Button::make($chat->is_active ? 'Остановить' : 'Включить')
                    ->method('toggleChat', ['chatId' => $chat->id])),
            ]),
        ];
    }

    public function saveConnection(Request $request, TelegramConnection $connection): void
    {
        $data = $request->validate([
            'connection.api_id' => ['required', 'integer', 'min:1'],
            'connection.api_hash' => ['nullable', 'regex:/^[a-fA-F0-9]{32}$/'],
        ])['connection'];
        $connection->load();
        $hash = $data['api_hash'] ?? config('telegram.api_hash');
        if (! $hash) {
            throw ValidationException::withMessages(['connection.api_hash' => 'Введите API hash.']);
        }
        if ($request->filled('connection.phone')) {
            $request->session()->put('telegram.phone', $request->input('connection.phone'));
        }
        $connection->save($request->user()->id, (int) $data['api_id'], $hash);
        Toast::info('Параметры сохранены. Теперь запросите код входа.');
    }

    private function authenticate(Request $request, callable $operation): void
    {
        app(TelegramConnection::class)->load();
        abort_unless((int) config('telegram.owner_user_id') === $request->user()->id, 403);
        try {
            $operation(app(TelegramAccount::class)->client());
        } catch (\Throwable $error) {
            $message = $error->getMessage();
            $reason = match (true) {
                str_contains($message, 'sync your date') => 'Часы сервера расходятся с Telegram. Синхронизируйте время хоста через NTP, затем перезапустите Telegram-процесс.',
                str_contains($message, 'Timeout'), str_contains($message, 'cancelled') => 'Telegram не ответил вовремя. Отправка кода не подтверждена. Повторите запрос позже.',
                str_contains($message, 'API_ID_INVALID') => 'Неверные API ID или API hash.',
                str_contains($message, 'PHONE_NUMBER_INVALID') => 'Telegram не принял номер телефона.',
                str_contains($message, 'FLOOD_WAIT'), str_contains($message, 'PHONE_NUMBER_FLOOD') => 'Слишком много попыток. Подождите перед повторным запросом.',
                str_contains($message, 'PHONE_CODE_INVALID') => 'Неверный код входа.',
                str_contains($message, 'PHONE_CODE_EXPIRED') => 'Код истёк. Запросите новый.',
                str_contains($message, 'PASSWORD_HASH_INVALID') => 'Неверный пароль 2FA.',
                default => 'Не удалось выполнить запрос Telegram ('.class_basename($error).'). Проверьте соединение и повторите попытку.',
            };
            $request->session()->put('telegram.code_status', ['type' => 'error', 'message' => $reason]);
            Toast::error($reason);
        }
    }

    public function sendCode(Request $request): void
    {
        $data = $request->validate(['connection.phone' => ['required', 'regex:/^\+[0-9]{7,15}$/']])['connection'];
        $request->session()->put('telegram.phone', $data['phone']);
        try {
            app(TelegramClock::class)->check();
        } catch (\RuntimeException $error) {
            $request->session()->put('telegram.code_status', ['type' => 'error', 'message' => $error->getMessage()]);
            Toast::error($error->getMessage());

            return;
        }
        $this->authenticate($request, function ($client) use ($data, $request): void {
            if ($client->getAuthorization() === API::LOGGED_IN) {
                $request->session()->put('telegram.code_status', ['type' => 'success', 'message' => 'Аккаунт уже подключён — код не нужен. Загрузите список чатов.']);
                Toast::info('Аккаунт уже подключён — код не нужен. Загрузите список чатов.');

                return;
            }
            $sent = $client->phoneLogin($data['phone']);
            $type = $sent['type']['_'] ?? '';
            $status = match ($type) {
                'auth.sentCodeTypeSms' => 'Telegram отправил код по SMS.',
                'auth.sentCodeTypeCall' => 'Ожидайте звонок Telegram с кодом.',
                default => 'Telegram принял запрос. Проверьте служебный чат Telegram на устройстве, где уже выполнен вход.',
            };
            $request->session()->put('telegram.code_status', ['type' => 'success', 'message' => $status]);
            Toast::info($status);
        });
    }

    public function confirmCode(Request $request): void
    {
        $data = $request->validate(['connection.code' => ['required', 'regex:/^[0-9]{4,8}$/']])['connection'];
        $this->authenticate($request, function ($client) use ($data): void {
            $client->completePhoneLogin($data['code']);
            Toast::info($client->getAuthorization() === API::LOGGED_IN
                ? 'Аккаунт подключён. Можно добавить рабочие чаты.' : 'Введите пароль двухэтапной аутентификации.');
        });
    }

    public function confirmPassword(Request $request): void
    {
        $data = $request->validate(['connection.password' => ['required', 'string', 'max:256']])['connection'];
        $this->authenticate($request, function ($client) use ($data): void {
            $client->complete2faLogin($data['password']);
            Toast::info('Аккаунт подключён. Можно добавить рабочие чаты.');
        });
    }

    public function checkConnection(Request $request): void
    {
        $this->authenticate($request, function ($client): void {
            Toast::info($client->getAuthorization() === API::LOGGED_IN
                ? 'Личный аккаунт подключён.' : 'Авторизация ещё не завершена.');
        });
    }

    public function loadChats(Request $request): void
    {
        $this->authenticate($request, function ($client) use ($request): void {
            if ($client->getAuthorization() !== API::LOGGED_IN) {
                Toast::warning('Сначала завершите вход в Telegram.');

                return;
            }
            $options = [];
            foreach ($client->getDialogIds() as $id) {
                $info = $client->getInfo($id);
                $peer = $info['Chat'] ?? $info['User'] ?? [];
                $title = $peer['title'] ?? trim(($peer['first_name'] ?? '').' '.($peer['last_name'] ?? ''));
                $options[(string) $id] = mb_substr($title ?: (string) $id, 0, 255);
            }
            asort($options);
            $request->session()->put('telegram.dialogs', $options);
            $this->availableChats = $options;
            Toast::info('Список загружен. Выберите рабочий чат ниже.');
        });
    }

    public function saveChat(Request $request): void
    {
        $selected = $request->input('chat.selected_id');
        if ($selected !== null && $selected !== '') {
            $options = $request->session()->get('telegram.dialogs', []);
            abort_unless(isset($options[(string) $selected]), 422);
            $request->merge(['chat' => array_merge($request->input('chat', []), [
                'chat_id' => $selected, 'title' => $options[(string) $selected],
            ])]);
        }
        $data = $request->validate([
            'chat.chat_id' => ['required', 'integer', 'not_in:0'],
            'chat.title' => ['required', 'string', 'max:255'],
            'chat.project_id' => ['nullable', 'integer', 'exists:projects,id'],
        ])['chat'];
        TelegramChat::query()->updateOrCreate([
            'user_id' => $request->user()->id,
            'chat_id' => $data['chat_id'],
        ], ['title' => $data['title'], 'project_id' => $data['project_id'] ?? null, 'is_active' => true]);
        Toast::info('Чат подключён. Приём сообщений работает при запущенном Telegram listener.');
    }

    public function loadHistory(Request $request): void
    {
        $data = $request->validate([
            'chatId' => ['required', 'integer'],
            'history.limit' => ['nullable', 'integer', 'in:50,100'],
        ]);
        $chat = TelegramChat::query()->where('user_id', $request->user()->id)->findOrFail($data['chatId']);
        if (! $chat->is_active) {
            Toast::warning('Сначала включите приём этого чата.');

            return;
        }
        ImportTelegramHistoryJob::dispatch($chat->id, (int) ($data['history']['limit'] ?? 100));
        Cache::put(ImportTelegramHistoryJob::statusKey($chat->id), 'Импорт поставлен в очередь. Обновите страницу для просмотра результата.', 3600);
        Toast::info('Загрузка истории поставлена в очередь.');
    }

    public function toggleChat(Request $request): void
    {
        $data = $request->validate(['chatId' => ['required', 'integer']]);
        $chat = TelegramChat::query()->where('user_id', $request->user()->id)->findOrFail($data['chatId']);
        $chat->update(['is_active' => ! $chat->is_active]);
        Toast::info('Настройка приёма сохранена.');
    }
}
