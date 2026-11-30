<?php

namespace App\Enums;

enum ProjectTaskSource: string
{
    case Redmine = 'redmine';
    case Jira = 'jira';
    case Aspro = 'aspro';
    case EmailThread = 'email_thread';
    case Subject = 'subject';
    case Telegram = 'telegram';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Redmine => 'Redmine',
            self::Jira => 'Jira',
            self::Aspro => 'Aspro',
            self::EmailThread => 'Переписка',
            self::Subject => 'Одна тема',
            self::Telegram => 'Telegram',
            self::Manual => 'Вручную',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $case) => [$case->value => $case->label()])
            ->all();
    }
}
