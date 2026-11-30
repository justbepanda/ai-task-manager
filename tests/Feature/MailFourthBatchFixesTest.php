<?php

namespace Tests\Feature;

use App\Domain\Classification\MessageClassifier;
use App\Enums\MessageClassification;
use App\Models\MailFilterSetting;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MailFourthBatchFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_known_figma_license_template_is_noise(): void
    {
        $mail = Message::factory()->create(['sender' => 'updates@figma.com', 'subject' => 'Your seat type has changed', 'body' => 'An admin has changed your seat to a View seat in Team.']);
        $this->assertSame(MessageClassification::Ignored, app(MessageClassifier::class)->classify($mail)->classification);
        $mail->subject = 'A designer mentioned you in a project';
        $this->assertNotSame(MessageClassification::Ignored, app(MessageClassifier::class)->classify($mail)->classification);
        $mail->subject = 'Your seat type has changed';
        $mail->sender = 'client@figma.com.attacker.test';
        $this->assertNotSame(MessageClassification::Ignored, app(MessageClassifier::class)->classify($mail)->classification);
    }

    public function test_existing_user_filters_for_calendar_and_portal_confirmations_are_preserved(): void
    {
        MailFilterSetting::current()->update(['blocked_domains' => ['calendar.yandex.ru'], 'subject_stop_words' => ['regex:/,\\s*(?:\\d+-комнатн|Студия\\s+.*?№)/ui']]);
        $calendar = Message::factory()->create(['sender' => 'calendar@calendar.yandex.ru', 'subject' => 'Сегодня, «Tekta / Kelnik»']);
        $this->assertSame(MessageClassification::Ignored, app(MessageClassifier::class)->classify($calendar)->classification);
        $portal = Message::factory()->create(['sender' => 'portal@tekta.com', 'subject' => 'Тестовый клиент, 2-комнатная евро № 361', 'body' => 'Клиент ознакомился с договором оферты.']);
        $this->assertSame(MessageClassification::Ignored, app(MessageClassifier::class)->classify($portal)->classification);
    }
}
