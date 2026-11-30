<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class MailSyncScheduleTest extends TestCase
{
    public function test_mail_sync_is_not_scheduled_when_disabled(): void
    {
        config(['mail_providers.sync_enabled' => false]);

        Artisan::call('schedule:list');

        $this->assertStringNotContainsString('SyncYandexMailJob', Artisan::output());
    }

    public function test_mail_sync_is_scheduled_when_enabled(): void
    {
        config([
            'mail_providers.sync_enabled' => true,
            'mail_providers.sync_interval_minutes' => 5,
        ]);

        Artisan::call('schedule:list');

        $this->assertStringContainsString('SyncYandexMailJob', Artisan::output());
    }
}
