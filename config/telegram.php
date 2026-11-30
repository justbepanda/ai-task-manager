<?php

return [
    'discussions' => ['batch_size' => 40, 'pause_seconds' => 45, 'max_wait_seconds' => 180, 'threshold' => 0.9],
    'api_id' => (int) env('TELEGRAM_API_ID', 0),
    'api_hash' => env('TELEGRAM_API_HASH', ''),
    'owner_user_id' => (int) env('TELEGRAM_OWNER_USER_ID', 0),
    'session' => storage_path('app/private/telegram/account.madeline'),
];
