<?php

declare(strict_types=1);

namespace App\Domain\Tasks;

use App\Enums\MailSource;
use App\Enums\MessageClassification;
use App\Models\Message;
use App\Models\ProjectTask;
use App\Support\EmailAddress;
use App\Support\MailRoutingText;

/** Recover a reply's work context when RFC threading headers are missing. */
final class MatchEmailDiscussion
{
    public function match(Message $incoming): ?ProjectTask
    {
        if ($incoming->source !== MailSource::Yandex || $incoming->received_at === null
            || ! in_array($incoming->classification, [MessageClassification::Client, MessageClassification::Unknown], true)) {
            return null;
        }
        if ($incoming->analysisCorrections()->whereIn('field', ['project_id', 'project_task_id'])->exists()) {
            return null;
        }
        $meetingUpdate = $this->isMeetingUpdate($incoming);
        $title = $this->title((string) $incoming->subject);
        if (mb_strlen($title) < 12 || count(preg_split('/\s+/u', $title) ?: []) < 2
            || preg_match('/^(?:сообщение о неисправности|новая заявка|заявка|обратная связь)/u', $title)
            || (! $meetingUpdate && MailSubjectGroupKey::stripPrefixes((string) $incoming->subject) === trim((string) $incoming->subject))) {
            return null;
        }
        $participants = $this->externalParticipants($incoming);
        if ($participants === []) {
            return null;
        }
        $tasks = [];
        $candidates = Message::query()->where('source', 'yandex')->where('user_id', $incoming->user_id)
            ->where('id', '!=', $incoming->id)->whereNotNull('project_task_id')
            ->whereIn('classification', $meetingUpdate ? ['client', 'unknown', 'technical'] : ['client', 'unknown'])
            ->whereBetween('received_at', $meetingUpdate
                ? [$incoming->received_at->copy()->subMinutes((int) config('mail_routing.meeting_update_minutes', 10)), $incoming->received_at->copy()->addMinutes((int) config('mail_routing.meeting_update_minutes', 10))]
                : [$incoming->received_at->copy()->subDays((int) config('mail_routing.email_discussion_days', 30)), $incoming->received_at->copy()->addDays((int) config('mail_routing.email_discussion_days', 30))])
            ->whereHas('projectTask', fn ($q) => $q->where('source', 'email_thread')->where('workflow_locked', false))
            ->whereDoesntHave('analysisCorrections', fn ($q) => $q->whereIn('field', ['project_id', 'project_task_id']))
            ->with(['projectTask', 'user:id,email'])->get();
        foreach ($candidates as $candidate) {
            if ($title !== $this->title((string) $candidate->subject)
                || array_intersect($participants, $this->externalParticipants($candidate)) === []) {
                continue;
            }
            if ($meetingUpdate && MailRoutingText::compact($candidate->body) !== MailRoutingText::compact($incoming->body)) {
                continue;
            }
            $task = $candidate->projectTask;
            if ($incoming->project_id !== null && $task->project_id !== null && $incoming->project_id !== $task->project_id) {
                continue;
            }
            $tasks[$task->id] = $task;
        }

        return count($tasks) === 1 ? array_values($tasks)[0] : null;
    }

    private function isMeetingUpdate(Message $message): bool
    {
        return preg_match('/^Звонок\s+\d+\s+мин\s+между\s+/iu', trim((string) $message->subject)) === 1
            && preg_match('~^;\s*Видеоконференция:\s*https://telemost(?:\.360)?\.yandex\.ru/j/[a-z0-9-]+/?\s*$~iu', MailRoutingText::compact($message->body)) === 1;
    }

    private function title(string $subject): string
    {
        return MailSubjectGroupKey::normalizeTitle(MailSubjectGroupKey::stripPrefixes($subject));
    }

    private function externalParticipants(Message $message): array
    {
        $own = array_map('strtolower', config('mail_providers.own_domains', []));
        $owner = EmailAddress::extract($message->user?->email);
        $mailbox = EmailAddress::extract(config('mail_providers.yandex.username'));
        $emails = array_merge(EmailAddress::extractMany($message->sender), EmailAddress::extractMany($message->recipients), EmailAddress::extractMany($message->cc));

        $external = fn ($email) => $email !== $owner && $email !== $mailbox && ! in_array(EmailAddress::domain($email), $own, true);
        $participants = array_values(array_unique(array_filter($emails, $external)));
        if ($participants === [] && in_array(EmailAddress::domain($message->sender), $own, true)
            && preg_match('/^(?:fwd?|пересл\.?)\s*:/iu', trim((string) $message->subject))
            && preg_match('/(?:Forwarded message|Пересылаемое сообщение)/iu', (string) $message->body)) {
            // Internal forwards often have only colleagues in the envelope. Use the original
            // sender from the forwarded header, not arbitrary contacts in signatures/body text.
            preg_match_all('/^(?:(?:From|От):\s*|\d{1,2}\.\d{1,2}\.\d{4},[^\r\n]*)([^\r\n]*)$/miu', (string) $message->body, $headers);
            preg_match_all('/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/iu', implode(' ', $headers[0] ?? []), $addresses);
            $participants = array_values(array_unique(array_filter(array_map('strtolower', $addresses[0] ?? []), $external)));
        }

        return $participants;
    }
}
