<?php

namespace App\AI;

/**
 * Model id from config for the active provider (logging when a call did not start).
 */
final class ConfiguredLlmModel
{
    public static function name(): string
    {
        $provider = (string) config('ai.provider', 'deepseek');
        $model = config('ai.'.$provider.'.model');

        return is_string($model) && $model !== '' ? $model : 'unknown';
    }
}
