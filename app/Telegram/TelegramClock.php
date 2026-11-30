<?php

declare(strict_types=1);

namespace App\Telegram;

use Illuminate\Support\Facades\Http;
use RuntimeException;

final class TelegramClock
{
    public function check(): void
    {
        $start = microtime(true);
        try {
            $response = Http::timeout(8)->withHeaders(['Cache-Control' => 'no-cache'])
                ->head('https://telegram.org/?clock_check='.bin2hex(random_bytes(8)));
            $date = $response->header('Date');
            $remote = $date ? strtotime($date) : false;
        } catch (\Throwable) {
            // The MTProto request will report connection errors; an unavailable HTTP probe
            // does not prove the clock is wrong.
            return;
        }
        if ($remote === false || ! $response->successful()) {
            return;
        }
        $difference = (int) round($remote - (($start + microtime(true)) / 2));
        if (abs($difference) > 30) {
            throw new RuntimeException('Часы сервера '.($difference > 0 ? 'отстают' : 'спешат')
                .' примерно на '.abs($difference).' сек. Синхронизируйте время хоста через NTP, затем повторите запрос кода.');
        }
    }
}
