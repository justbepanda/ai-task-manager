<?php

declare(strict_types=1);

namespace App\Domain\Tasks;

use App\Domain\Projects\RedmineSubjectProjectExtractor;
use App\Enums\MailSource;
use App\Enums\ProjectTaskSource;
use App\Enums\ProjectTaskStatus;
use App\Models\Message;
use App\Models\ProjectTask;

/**
 * Detects external task identity from mail subject (Redmine / Jira).
 */
final class ProjectTaskKeyExtractor
{
    /**
     * @return array{
     *     source: ProjectTaskSource,
     *     external_key: string,
     *     title: string|null,
     *     status: ProjectTaskStatus|null
     * }|null
     */
    public function extract(Message $message): ?array
    {
        if ($message->source === MailSource::Telegram) {
            return null;
        }

        $subject = MailSubjectGroupKey::stripPrefixes((string) ($message->subject ?? ''));
        if ($subject === '') {
            return $this->extractRedmineBody($message);
        }

        if ($redmine = $this->extractRedmine($subject)) {
            return $redmine;
        }

        if ($jira = $this->extractJira($subject)) {
            return $jira;
        }

        if ($aspro = $this->extractAspro($subject)) {
            return $aspro;
        }

        return null;
    }

    /**
     * @return array{
     *     source: ProjectTaskSource,
     *     external_key: string,
     *     title: string|null,
     *     status: ProjectTaskStatus|null
     * }|null
     */
    private function extractRedmineBody(Message $message): ?array
    {
        $trustedSender = app(RedmineSubjectProjectExtractor::class)->appliesTo($message);
        $body = (string) $message->body;
        if (preg_match('/^(?:Bug|Support|Feature|New|Task|Other)\s+#(\d+):\s*([^\r\n]+)/mu', $body, $m) !== 1
            || preg_match('~https?://[^\s/]+/issues/'.preg_quote($m[1], '~').'(?:[\s#?/]|$)~u', $body) !== 1) {
            return null;
        }
        if (! $trustedSender) {
            // A partially broken import may have lost From/Subject. Never infer its sender;
            // recover only an already known ticket with matching title and trusted tracker URL.
            if ($message->source !== MailSource::Yandex || trim((string) $message->sender) !== ''
                || preg_match('~https?://([^\s/]+)/issues/'.preg_quote($m[1], '~').'(?:[\s#?/]|$)~u', $body, $url) !== 1
                || ! in_array(strtolower($url[1]), config('mail_routing.redmine_hosts', []), true)
                || preg_match('/^Задача\s+#'.preg_quote($m[1], '/').'\s+была обновлена/mu', $body) !== 1) {
                return null;
            }
            $known = ProjectTask::query()->where('source', 'redmine')->where('external_key', $m[1])->first();
            if ($known === null || MailSubjectGroupKey::normalizeTitle((string) $known->title) !== MailSubjectGroupKey::normalizeTitle(trim($m[2]))) {
                return null;
            }
        }
        preg_match('/^\*?\s*Статус:\s*([^\r\n]+)/mu', $body, $status);

        return ['source' => ProjectTaskSource::Redmine, 'external_key' => $m[1],
            'title' => mb_substr(trim($m[2]), 0, 180), 'status' => $this->statusFromHint(trim($status[1] ?? ''))];
    }

    private function extractRedmine(string $subject): ?array
    {
        // [Project - Bug #99139] (Обратная связь) Title…
        if (preg_match('/\[([^\]]*?#(\d+)[^\]]*)\]\s*(?:\(([^)]+)\))?\s*(.*)$/u', $subject, $m) !== 1) {
            return null;
        }

        $issueId = $m[2];
        $statusHint = isset($m[3]) ? trim($m[3]) : '';
        $titleTail = trim($m[4] ?? '');
        $bracket = trim($m[1]);

        $title = $titleTail !== ''
            ? $titleTail
            : (preg_match('/^(.*?)\s+-\s+.+?#\d+/u', $bracket, $b) === 1 ? trim($b[1]).' #'.$issueId : '#'.$issueId);

        return [
            'source' => ProjectTaskSource::Redmine,
            'external_key' => $issueId,
            'title' => mb_strlen($title) > 180 ? mb_substr($title, 0, 177).'…' : $title,
            'status' => $this->statusFromHint($statusHint),
        ];
    }

    /**
     * @return array{
     *     source: ProjectTaskSource,
     *     external_key: string,
     *     title: string|null,
     *     status: ProjectTaskStatus|null
     * }|null
     */
    private function extractJira(string $subject): ?array
    {
        // [Jira] (GIG-32) «Title»  or bare GIG-32
        if (preg_match('/\(([A-Z][A-Z0-9]+-\d+)\)/u', $subject, $m) === 1
            || preg_match('/\b([A-Z][A-Z0-9]+-\d+)\b/u', $subject, $m) === 1
        ) {
            $key = $m[1];
            $title = $subject;
            if (preg_match('/[«"]([^»"]+)[»"]/u', $subject, $t) === 1) {
                $title = $t[1];
            }

            return [
                'source' => ProjectTaskSource::Jira,
                'external_key' => $key,
                'title' => mb_strlen($title) > 180 ? mb_substr($title, 0, 177).'…' : $title,
                'status' => null,
            ];
        }

        return null;
    }

    /**
     * Aspro.Cloud: «Уведомление <task title>» / «Уведомление Задача: <title>».
     * No numeric id — stable key is a hash of the normalized title.
     *
     * @return array{
     *     source: ProjectTaskSource,
     *     external_key: string,
     *     title: string|null,
     *     status: ProjectTaskStatus|null
     * }|null
     */
    private function extractAspro(string $subject): ?array
    {
        if (preg_match('/^Уведомление\s+(?:Задача:\s*)?(.+)$/ui', $subject, $m) !== 1) {
            return null;
        }

        $title = trim($m[1]);
        $normalized = MailSubjectGroupKey::normalizeTitle($title);
        if ($normalized === '' || $normalized === 'чат') {
            return null;
        }

        $key = 'aspro:'.substr(hash('sha256', $normalized), 0, 20);

        return [
            'source' => ProjectTaskSource::Aspro,
            'external_key' => $key,
            'title' => mb_strlen($title) > 180 ? mb_substr($title, 0, 177).'…' : $title,
            'status' => null,
        ];
    }

    private function statusFromHint(string $hint): ?ProjectTaskStatus
    {
        $hint = mb_strtolower(trim($hint));
        if ($hint === '') {
            return null;
        }

        return match (true) {
            str_contains($hint, 'обратная связь') => ProjectTaskStatus::Feedback,
            str_contains($hint, 'в работе') => ProjectTaskStatus::InProgress,
            str_contains($hint, 'новая') || str_contains($hint, 'новый') => ProjectTaskStatus::Open,
            str_contains($hint, 'решен') || str_contains($hint, 'закрыт') || str_contains($hint, 'готов') => ProjectTaskStatus::Done,
            default => ProjectTaskStatus::Unknown,
        };
    }
}
