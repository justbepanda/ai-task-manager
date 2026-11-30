<?php

namespace App\Support;

use Illuminate\Support\Str;

class SensitiveDataSanitizer
{
    private const SECRET_KEYS = [
        'password',
        'passwd',
        'secret',
        'api_key',
        'apikey',
        'token',
        'access_token',
        'refresh_token',
        'authorization',
        'auth',
        'credential',
        'credentials',
        'yandex_imap_password',
        'imap_password',
        'private_key',
    ];

    private const MAX_STRING = 500;

    private const MAX_JSON = 2000;

    /** Redact credentials at the outbound LLM boundary, keeping JSON structurally intact. */
    public static function redactPrompt(string $prompt): string
    {
        $decoded = json_decode($prompt, true);
        if (is_array($decoded)) {
            $redact = function ($value, $key = null) use (&$redact) {
                if (is_string($key) && in_array(strtolower(str_replace(['-', ' '], '_', $key)), self::SECRET_KEYS, true)) {
                    return '[redacted]';
                }
                if (is_array($value)) {
                    $out = [];
                    foreach ($value as $k => $v) {
                        $out[$k] = $redact($v, $k);
                    }

                    return $out;
                }

                return is_string($value) ? self::redactText($value) : $value;
            };

            return json_encode($redact($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }

        return self::redactText($prompt);
    }

    private static function redactText(string $text): string
    {
        $text = preg_replace('/([?&](?:password|passwd|token|api_key|access_token|refresh_token)=)[^&#\s]+/iu', '$1[redacted]', $text) ?? $text;
        $text = preg_replace('/((?:пароль|password|passwd|api[_ -]?key|access[_ -]?token|refresh[_ -]?token)\s*[:=](?:\s|<\/?(?:b|strong|span|i)[^>]*>)*)(?:"[^"\r\n]*"|\'[^\'\r\n]*\'|[^\s<]+)/iu', '$1[redacted]', $text) ?? $text;

        $text = preg_replace('~(доступы\s*:?\s*)[^\s/<>()"\']+\s*/\s*[^\s<>()"\']+~iu', '$1[redacted] / [redacted]', $text) ?? $text;

        return preg_replace('/(Bearer\s+)[a-z0-9._~+\/=-]{8,}/iu', '$1[redacted]', $text) ?? $text;
    }

    /**
     * @param  array<string, mixed>|null  $details
     * @return array<string, mixed>|null
     */
    public static function sanitizeDetails(?array $details): ?array
    {
        if ($details === null) {
            return null;
        }

        return self::walk($details);
    }

    /**
     * Truncated sanitized JSON for AI debug logs (no API keys).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function truncateJson(array $payload, int $max = self::MAX_JSON): string
    {
        $clean = self::walk($payload);
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if (! is_string($json)) {
            return '{}';
        }

        return Str::limit($json, $max, '…');
    }

    /**
     * Short human-readable summary for Orchid tables.
     *
     * @param  array<string, mixed>|null  $details
     */
    public static function summary(?array $details, int $limit = 120): string
    {
        if ($details === null || $details === []) {
            return '—';
        }

        $clean = self::walk($details);
        $parts = [];

        foreach ($clean as $key => $value) {
            $label = AdminLabels::detailKey((string) $key);
            if (is_scalar($value) || $value === null) {
                $parts[] = $label.'='.(string) ($value ?? 'null');
            } elseif (is_array($value)) {
                $parts[] = $label.'=['.count($value).']';
            }
            if (count($parts) >= 6) {
                break;
            }
        }

        return Str::limit(implode(', ', $parts), $limit);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function walk(array $data): array
    {
        $out = [];

        foreach ($data as $key => $value) {
            $keyStr = is_string($key) ? $key : (string) $key;

            if (self::isSecretKey($keyStr)) {
                $out[$keyStr] = '[redacted]';

                continue;
            }

            if (is_array($value)) {
                $out[$keyStr] = self::walk($value);

                continue;
            }

            if (is_string($value)) {
                $out[$keyStr] = Str::limit($value, self::MAX_STRING, '…');

                continue;
            }

            $out[$keyStr] = $value;
        }

        return $out;
    }

    private static function isSecretKey(string $key): bool
    {
        $normalized = strtolower(str_replace(['-', ' '], '_', $key));

        foreach (self::SECRET_KEYS as $secret) {
            if ($normalized === $secret || str_contains($normalized, $secret)) {
                return true;
            }
        }

        return false;
    }
}
