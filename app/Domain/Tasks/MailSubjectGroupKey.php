<?php

declare(strict_types=1);

namespace App\Domain\Tasks;

/**
 * Stable key for "these mails are the same task" when email threading is absent.
 */
final class MailSubjectGroupKey
{
    public static function stripPrefixes(string $subject): string
    {
        $subject = trim(html_entity_decode($subject, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $previous = null;

        while ($previous !== $subject) {
            $previous = $subject;
            $stripped = preg_replace('/^(re(?:\[\d+\])?|fw|fwd|пересл\.?|ответ)\s*:\s*/iu', '', $subject);
            $subject = trim((string) $stripped);
        }

        return $subject;
    }

    public static function normalizeTitle(string $title): string
    {
        $title = mb_strtolower(trim($title));
        $title = str_replace(['—', '–', '−'], '-', $title);
        $title = preg_replace('/\s+/u', ' ', $title) ?? $title;
        $title = preg_replace('/[^\p{L}\p{N}\s\-#]+/u', '', $title) ?? $title;

        return trim($title);
    }

    /**
     * Redmine issue, Jira key, or Aspro notification title.
     * Null when the subject is an ordinary letter.
     */
    public static function groupKey(string $subject): ?string
    {
        $subject = self::stripPrefixes($subject);
        if ($subject === '') {
            return null;
        }

        if (preg_match('/\[([^\]]*?#(\d+)[^\]]*)\]/u', $subject, $m) === 1) {
            return 'redmine:'.$m[2];
        }

        if (preg_match('/\b([A-Z][A-Z0-9]+-\d+)\b/u', $subject, $m) === 1) {
            return 'jira:'.$m[1];
        }

        if (preg_match('/^Уведомление\s+(?:Задача:\s*)?(.+)$/ui', $subject, $m) === 1) {
            $title = self::normalizeTitle($m[1]);
            if ($title === '' || $title === 'чат') {
                return null;
            }

            return 'aspro:'.substr(hash('sha256', $title), 0, 20);
        }

        return null;
    }

    /**
     * Identical technical subjects that are not a known tracker pattern.
     */
    public static function looseSubjectKey(string $subject): ?string
    {
        $normalized = self::normalizeTitle(self::stripPrefixes($subject));
        // Short repeated subjects ("Сообщение о неисправности") are different incidents.
        if (mb_strlen($normalized) < 40) {
            return null;
        }

        return 'subj:'.substr(hash('sha256', $normalized), 0, 20);
    }
}
