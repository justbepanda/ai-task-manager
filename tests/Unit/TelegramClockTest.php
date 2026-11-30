<?php

namespace Tests\Unit;

use App\Telegram\TelegramClock;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramClockTest extends TestCase
{
    public function test_clock_drift_is_reported_before_login(): void
    {
        Http::fake(['telegram.org/*' => Http::response('', 200, ['Date' => gmdate('D, d M Y H:i:s \G\M\T', time() + 75)])]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Часы сервера отстают');
        app(TelegramClock::class)->check();
    }

    public function test_synchronized_clock_passes(): void
    {
        Http::fake(['telegram.org/*' => Http::response('', 200, ['Date' => gmdate('D, d M Y H:i:s \G\M\T')])]);
        app(TelegramClock::class)->check();
        Http::assertSentCount(1);
    }
}
