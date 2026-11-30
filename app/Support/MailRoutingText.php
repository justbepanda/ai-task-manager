<?php

declare(strict_types=1);

namespace App\Support;

final class MailRoutingText
{
    public static function compact(?string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }

    /** Demo links illustrate a product; they do not identify the client project. */
    public static function projectRoutingText(?string $value): string
    {
        $text = self::compact($value);
        foreach (self::urls($text) as $url) {
            $offset = strpos($text, $url);
            if ($offset === false) {
                continue;
            }
            $start = max(0, $offset - 500);
            $before = mb_strcut($text, $start, $offset - $start, 'UTF-8');
            $after = mb_strcut($text, $offset + strlen($url), 180, 'UTF-8');
            $before = str_replace('>', ' ', $before);
            $after = str_replace('>', ' ', $after);
            $explicitDemo = preg_match('/(?:демо(?:нстрационн\p{L}*)?|тестов\p{L}*)\s+(?:сайт|стенд|пример|верси\p{L}*)[^.!?]{0,100}$/iu', $before);
            $productPreview = preg_match('/ознаком(?:иться|ления)\s+с\s+(?:новым\s+)?продуктом.{0,100}$/iu', $before)
                && preg_match('/^\s*\(\s*доступы\b/iu', $after);
            if ($explicitDemo || $productPreview) {
                $text = str_replace($url, '[адрес примера продукта]', $text);
            }
        }

        return $text;
    }

    /** @return list<string> */
    public static function urls(?string $text): array
    {
        preg_match_all('~https?://[^\s<>"\'\[\]]+~iu', html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches);

        return array_map(static fn (string $url): string => rtrim($url, '.,;)'), $matches[0] ?? []);
    }

    /** Read human document names, never query parameters or arbitrary external URLs. */
    public static function projectLinkTitles(?string $text): string
    {
        $titles = [];
        foreach (self::urls($text) as $url) {
            $parts = parse_url($url);
            if (! is_array($parts) || ! in_array(strtolower($parts['host'] ?? ''), ['figma.com', 'www.figma.com'], true)) {
                continue;
            }
            if (preg_match('~^/(?:file|design|proto)/[^/]+/([^/]+)~u', $parts['path'] ?? '', $match)) {
                $titles[] = self::compact(str_replace(['-', '_'], ' ', rawurldecode($match[1])));
            }
        }

        return implode(' ', $titles);
    }
}
