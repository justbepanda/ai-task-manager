<?php

namespace App\Enums;

enum MailSource: string
{
    case Yandex = 'yandex';
    case Telegram = 'telegram';
    case Seed = 'seed';
}
