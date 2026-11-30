<?php

declare(strict_types=1);

namespace App\Enums;

enum TaskWorkflowStatus: string
{
    case NeedsReply = 'needs_reply';
    case InProgress = 'in_progress';
    case WaitingClient = 'waiting_client';
    case NeedsTesting = 'needs_testing';
    case Closed = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::NeedsReply => 'Нужно ответить',
            self::InProgress => 'У специалиста',
            self::WaitingClient => 'Ждёт клиента',
            self::NeedsTesting => 'Нужно тестирование',
            self::Closed => 'Закрыта',
        };
    }

    public function sortOrder(): int
    {
        return match ($this) {
            self::NeedsReply => 1,
            self::NeedsTesting => 2,
            self::WaitingClient => 3,
            self::InProgress => 4,
            self::Closed => 5,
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
