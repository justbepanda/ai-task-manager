<?php

declare(strict_types=1);

namespace App\Enums;

enum ProjectMemoryKind: string
{
    case Person = 'person';
    case Rule = 'rule';
    case Mechanic = 'mechanic';
    case Note = 'note';

    public function label(): string
    {
        return match ($this) {
            self::Person => 'Человек',
            self::Rule => 'Правило',
            self::Mechanic => 'Механика',
            self::Note => 'Заметка',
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
