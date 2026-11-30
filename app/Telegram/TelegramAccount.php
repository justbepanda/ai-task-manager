<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Models\User;
use danog\MadelineProto\API;
use danog\MadelineProto\Logger;
use danog\MadelineProto\Settings;
use Illuminate\Support\Facades\File;
use RuntimeException;

final class TelegramAccount
{
    public function client(): API
    {
        app(TelegramConnection::class)->load();
        if (! config('telegram.api_id') || ! config('telegram.api_hash') || ! config('telegram.owner_user_id')) {
            throw new RuntimeException('Укажите TELEGRAM_API_ID, TELEGRAM_API_HASH и TELEGRAM_OWNER_USER_ID в .env.');
        }
        if (! User::query()->whereKey(config('telegram.owner_user_id'))->exists()) {
            throw new RuntimeException('Пользователь TELEGRAM_OWNER_USER_ID не найден.');
        }
        $session = config('telegram.session');
        File::ensureDirectoryExists(dirname($session), 0700);
        $settings = new Settings;
        $settings->getConnection()->setIpv6(false)->setTimeout(15.0);
        $settings->getRpc()->setRpcDropTimeout(30)->setFloodTimeout(0);
        $settings->getAppInfo()->setApiId(config('telegram.api_id'))->setApiHash(config('telegram.api_hash'));
        $settings->getLogger()->setType(Logger::FILE_LOGGER)
            ->setExtra(dirname($session).'/client.log')->setLevel(Logger::ERROR);

        // Laravel uses a front controller. MadelineProto's web-runner path detection
        // assumes physical URI directories, so use its CLI process runner only.
        $serverName = $_SERVER['SERVER_NAME'] ?? null;
        unset($_SERVER['SERVER_NAME']);
        try {
            $client = new API($session, $settings);
            $client->getAuthorization(); // Finish async initialization before restoring HTTP globals.

            return $client;
        } finally {
            if ($serverName !== null) {
                $_SERVER['SERVER_NAME'] = $serverName;
            }
        }
    }
}
