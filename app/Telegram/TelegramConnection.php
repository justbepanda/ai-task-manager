<?php

declare(strict_types=1);

namespace App\Telegram;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;

final class TelegramConnection
{
    public function load(): void
    {
        $path = storage_path('app/private/telegram/connection.enc');
        if (is_file($path)) {
            $data = json_decode(Crypt::decryptString(File::get($path)), true, flags: JSON_THROW_ON_ERROR);
            config(['telegram.api_id' => $data['api_id'], 'telegram.api_hash' => $data['api_hash'], 'telegram.owner_user_id' => $data['owner']]);
        }
    }

    public function save(int $owner, int $apiId, string $hash): void
    {
        $this->load();
        abort_if(config('telegram.owner_user_id') && (int) config('telegram.owner_user_id') !== $owner, 403);
        $path = storage_path('app/private/telegram/connection.enc');
        File::ensureDirectoryExists(dirname($path), 0700);
        File::put($path, Crypt::encryptString(json_encode(['owner' => $owner, 'api_id' => $apiId, 'api_hash' => $hash], JSON_THROW_ON_ERROR)));
        chmod($path, 0600);
        $this->load();
    }
}
