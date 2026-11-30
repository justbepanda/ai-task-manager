<?php

declare(strict_types=1);

namespace App\Support;

final class AdminTag
{
    public static function make(string $label, string $value, ?string $url = null, string $tone = 'neutral'): string
    {
        $tones = ['neutral', 'blue', 'green', 'orange', 'purple', 'red'];
        $tone = in_array($tone, $tones, true) ? $tone : 'neutral';
        $text = '<span class="admin-tag-label">'.e($label).':</span> <span class="admin-tag-value">'.e($value).'</span>';
        $attributes = ' class="admin-tag admin-tag--'.$tone.'" title="'.e($label.': '.$value).'"';

        return $url === null ? '<span'.$attributes.'>'.$text.'</span>' : '<a'.$attributes.' href="'.e($url).'">'.$text.'</a>';
    }
}
