<?php

declare(strict_types=1);

namespace App\Domain\Tasks;

use App\Enums\MailSource;
use App\Enums\MessageClassification;
use App\Models\Message;
use App\Models\ProjectTask;
use App\Support\EmailAddress;

/** Pair the raw and human-readable notifications of one RBI form submission. */
final class MatchSiteLeadNotification
{
    public function identity(Message $message): ?array
    {
        if ($message->source !== MailSource::Yandex || EmailAddress::extract($message->sender) !== 'noreply@rbi.ru') {
            return null;
        }
        $kind = match (trim((string) $message->subject)) {
            'Заказ обратного звонка', 'Заявка на обратный звонок' => 1,
            'Заявка на бронирование' => 2,
            'Заявка на получение ипотеки' => 3,
            default => null,
        };
        if ($kind === null) {
            return null;
        }
        $body = html_entity_decode(strip_tags((string) $message->body), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $body) ?: []), fn ($line) => $line !== ''));
        $date = null;
        if (preg_match('/^ФИО:\s*([^\r\n]+)$/mu', $body, $name)
            && preg_match('/^Телефон:\s*([^\r\n]+)$/mu', $body, $phone)) {
            $format = 'readable';
            $name = trim($name[1]);
            $phone = $phone[1];
            if (preg_match('/^Дата создания:\s*(\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2})/mu', $body, $match)) {
                $date = $match[1];
            }
        } else {
            if (! preg_match('/^\d{4,}$/', $lines[0] ?? '')) {
                return null;
            }
            $dateIndex = null;
            foreach (array_slice($lines, 0, 4) as $index => $line) {
                if (preg_match('/^\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2}$/', $line)) {
                    $dateIndex = $index;
                    break;
                }
            }
            if ($dateIndex === null || ($lines[$dateIndex + 1] ?? '') !== (string) $kind) {
                return null;
            }
            $date = $lines[$dateIndex];
            $name = $phone = null;
            foreach ($lines as $index => $line) {
                if ($index > $dateIndex + 1 && filter_var($line, FILTER_VALIDATE_IP)) {
                    $name = $lines[$index - 1] ?? null;
                    $phone = $lines[$index + 1] ?? null;
                    break;
                }
            }
            $format = 'raw';
        }
        $phone = preg_replace('/\D/', '', (string) $phone);
        if (strlen($phone) !== 11 || ! in_array($phone[0], ['7', '8'], true)
            || ! is_string($name) || ! preg_match('/^[\p{L}][\p{L}\s.\'-]{0,100}$/u', $name)) {
            return null;
        }

        return ['kind' => $kind, 'format' => $format, 'phone' => '7'.substr($phone, 1),
            'name' => mb_strtolower(preg_replace('/\s+/u', ' ', trim($name))), 'date' => $date];
    }

    public function match(Message $incoming): ?ProjectTask
    {
        $info = $this->identity($incoming);
        if ($info === null || $incoming->classification !== MessageClassification::SiteLead
            || $incoming->project_id === null || $incoming->received_at === null
            || $incoming->analysisCorrections()->whereIn('field', ['project_id', 'project_task_id'])->exists()) {
            return null;
        }
        $rows = Message::query()->where('source', 'yandex')->where('user_id', $incoming->user_id)
            ->where('project_id', $incoming->project_id)->where('classification', 'site_lead')
            ->where('id', '!=', $incoming->id)->whereNotNull('project_task_id')
            ->whereNotIn('processing_status', ['pending', 'failed'])
            ->whereBetween('received_at', [$incoming->received_at->copy()->subMinutes(3), $incoming->received_at->copy()->addMinutes(3)])
            ->whereDoesntHave('analysisCorrections', fn ($q) => $q->whereIn('field', ['project_id', 'project_task_id']))
            ->whereHas('projectTask', fn ($q) => $q->where('source', 'email_thread')->where('workflow_locked', false))
            ->with('projectTask')->get();
        $tasks = [];
        foreach ($rows as $candidate) {
            $other = $this->identity($candidate);
            $task = $candidate->projectTask;
            if ($other === null || $task->project_id !== $incoming->project_id
                || $info['format'] === $other['format'] || $info['kind'] !== $other['kind']
                || $info['phone'] !== $other['phone'] || $info['name'] !== $other['name']
                || ($info['date'] !== null && $other['date'] !== null && $info['date'] !== $other['date'])) {
                continue;
            }
            // One raw + one readable mail only: a later real submission must get a new task.
            foreach ($task->messages()->where('id', '!=', $incoming->id)->get() as $member) {
                if (($this->identity($member)['format'] ?? null) === $info['format']) {
                    continue 2;
                }
            }
            $tasks[$task->id] = $task;
        }

        return count($tasks) === 1 ? array_values($tasks)[0] : null;
    }
}
