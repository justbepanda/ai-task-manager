<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Telegram\AccountMessageHandler;
use App\Telegram\TelegramAccount;
use danog\MadelineProto\API;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class TelegramAccountCommand extends Command
{
    protected $signature = 'telegram:account {action : login, dialogs or listen}';

    protected $description = 'Подключение и чтение выбранных чатов личного аккаунта Telegram';

    public function handle(TelegramAccount $account): int
    {
        $action = $this->argument('action');
        if (! in_array($action, ['login', 'dialogs', 'listen'], true)) {
            $this->error('Доступно: login, dialogs, listen.');

            return self::FAILURE;
        }
        $lock = Cache::lock('telegram-account:'.config('telegram.owner_user_id'), 86400);
        if (! $lock->get()) {
            $this->error('Telegram уже запущен в другом процессе.');

            return self::FAILURE;
        }
        try {
            $client = $account->client();
            if ($action === 'login') {
                $client->start();
                if ($client->isSelfBot()) {
                    $this->error('Нужен личный аккаунт, не бот.');

                    return self::FAILURE;
                }
                $this->info('Аккаунт подключён. Выберите рабочие чаты в разделе Telegram.');

                return self::SUCCESS;
            }
            if ($client->getAuthorization() !== API::LOGGED_IN || $client->isSelfBot()) {
                $this->error('Сначала выполните telegram:account login в интерактивном терминале.');

                return self::FAILURE;
            }
            if ($action === 'dialogs') {
                foreach ($client->getDialogIds() as $id) {
                    $info = $client->getInfo($id);
                    $peer = $info['Chat'] ?? $info['User'] ?? [];
                    $this->line($id.'  '.($peer['title'] ?? trim(($peer['first_name'] ?? '').' '.($peer['last_name'] ?? ''))));
                }

                return self::SUCCESS;
            }
            $this->info('Приём новых сообщений из выбранных чатов. Остановка: Ctrl+C.');
            $client->startAndLoop(AccountMessageHandler::class);

            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('Не удалось подключить Telegram. Проверьте конфигурацию, сеть и авторизацию.');

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
