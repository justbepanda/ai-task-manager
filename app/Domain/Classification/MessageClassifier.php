<?php

namespace App\Domain\Classification;

use App\Domain\Classification\DTO\ClassificationResult;
use App\Domain\Tasks\ProjectTaskKeyExtractor;
use App\Enums\MailSource;
use App\Enums\MessageClassification;
use App\Enums\ProjectStatus;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectMatchingRule;
use App\Support\EmailAddress;
use App\Support\EmailLatestReplyExtractor;
use App\Support\MailRoutingText;
use Illuminate\Support\Collection;

/**
 * Deterministic classification — first match wins (AGENTS §6, §22):
 * 0. site_lead (forms from known domains; before blacklist noreply@)
 * 1. ignored (global MailFilterMatcher blacklist)
 * 2. technical  3. newsletter  4. personal  5. client  6. unknown
 *
 * `ignored` is for system/Yandex-ID/security mail (admin blacklist).
 * `technical` remains for project-related sources (Redmine/Jira/etc.).
 * `site_lead` is website booking/callback forms — not ordinary client mail.
 */
class MessageClassifier
{
    public function __construct(
        private readonly MailFilterMatcher $mailFilterMatcher,
        private readonly SiteLeadMatcher $siteLeadMatcher,
    ) {}

    public function classify(Message $message): ClassificationResult
    {
        if ($message->source === MailSource::Telegram) {
            return new ClassificationResult(MessageClassification::Unknown, 0.2, ['telegram_requires_context']);
        }

        if (preg_match('/^(?:пароль|password)\s+[a-z0-9][a-z0-9_. -]*$/iu', trim((string) $message->subject)) === 1
            && mb_strlen((string) $message->body) < 2000) {
            return new ClassificationResult(MessageClassification::Ignored, 0.99, ['credential_delivery_no_llm']);
        }

        // Before ignored: noreply@rbi.ru is on the blacklist but site leads are project work.
        if ($result = $this->matchSiteLead($message)) {
            return $result;
        }

        if ($this->isSiteConsentConfirmation($message)) {
            return new ClassificationResult(MessageClassification::Ignored, 0.99, ['site_consent_confirmation']);
        }

        if ($result = $this->matchIgnored($message)) {
            return $result;
        }

        $domain = EmailAddress::domain($message->sender);
        foreach (config('classification.system_notifications', []) as $rule) {
            $subjectMatches = isset($rule['subject_pattern'])
                ? preg_match($rule['subject_pattern'], trim((string) $message->subject)) === 1
                : mb_strtolower(trim((string) $message->subject)) === mb_strtolower($rule['subject'] ?? '');
            if (in_array($domain, $rule['domains'] ?? [], true)
                && $subjectMatches
                && mb_stripos(MailRoutingText::compact($message->body), $rule['body_marker']) !== false) {
                return new ClassificationResult(MessageClassification::Ignored, 0.99, ['system_notification:'.$rule['key']]);
            }
        }

        $headers = $this->normalizedHeaders($message);
        if (strtolower((string) ($headers['auto-submitted'] ?? '')) === 'auto-replied'
            || preg_match('/^(?:automatic reply|auto(?:matic)?[- ]reply|out of office|автоматический ответ)\s*:/iu', trim((string) $message->subject))) {
            return new ClassificationResult(MessageClassification::Ignored, 0.99, ['automatic_reply_context_only']);
        }

        $newsletter = $this->matchNewsletter($message);
        if ($newsletter !== null && $this->newsletterMayOverrideTechnical($message) && ! $this->hasTrackerContext($message)) {
            return $newsletter;
        }

        if ($result = $this->matchTechnical($message)) {
            return $result;
        }

        if ($newsletter !== null) {
            return $newsletter;
        }

        if ($result = $this->matchPersonal($message)) {
            return $result;
        }

        if ($result = $this->matchClient($message)) {
            return $result;
        }

        return new ClassificationResult(
            classification: MessageClassification::Unknown,
            confidence: (float) config('classification.confidence.unknown', 0.2),
            reasons: ['no_deterministic_rule_matched'],
        );
    }

    private function isSiteConsentConfirmation(Message $message): bool
    {
        $subject = trim((string) $message->subject);
        if (! preg_match('/,\s*№\s*\d+\s*$/u', $subject)
            || preg_match('/^(?:re|fw|fwd)(?:\[\d+\])?\s*:/iu', $subject)) {
            return false;
        }
        $domain = EmailAddress::domain($message->sender);
        $allowed = false;
        foreach (EmailAddress::normalizeList(config('classification.site_lead_domains', [])) as $source) {
            if ($domain !== null && ($domain === $source || str_ends_with($domain, '.'.$source))) {
                $allowed = true;
            }
        }
        if (! $allowed) {
            return false;
        }
        $body = MailRoutingText::compact($message->body);
        $body = preg_replace('/^ЖК\s+.{1,200}?,\s*корпус\s+[^,]+,\s*№\s*\d+\s+/iu', '', $body) ?? $body;

        return preg_match('/^(?:Я,\s+.{1,200},\s*подтверждаю правильность внесенных мною данных|Клиент\s+.{1,200}\s+ознакомился с договором оферты и подтверждает свое согласие с ним)\.?\s*$/iu', $body) === 1;
    }

    private function matchIgnored(Message $message): ?ClassificationResult
    {
        $reason = $this->mailFilterMatcher->match($message);
        if ($reason === null) {
            return null;
        }

        return new ClassificationResult(
            MessageClassification::Ignored,
            (float) config('classification.confidence.ignored', 0.99),
            [$reason],
        );
    }

    private function matchSiteLead(Message $message): ?ClassificationResult
    {
        if (! $this->siteLeadMatcher->matches($message)) {
            return null;
        }

        return new ClassificationResult(
            MessageClassification::SiteLead,
            (float) config('classification.confidence.site_lead', 0.93),
            ['site_lead_form'],
        );
    }

    private function matchTechnical(Message $message): ?ClassificationResult
    {
        if (trim((string) $message->sender) === '' && trim((string) $message->subject) === ''
            && app(ProjectTaskKeyExtractor::class)->extract($message) !== null) {
            return new ClassificationResult(MessageClassification::Technical, 0.99, ['recovered_existing_tracker_ticket']);
        }
        $senderEmail = EmailAddress::extract($message->sender);
        $senderDomain = EmailAddress::domain($message->sender);
        $subject = (string) ($message->subject ?? '');
        $body = (string) ($message->body ?? '');
        $haystack = $subject.' '.$body;

        foreach (config('classification.technical_senders', []) as $pattern) {
            $pattern = strtolower(trim((string) $pattern));
            if ($pattern === '') {
                continue;
            }

            if ($senderEmail !== null && ($senderEmail === $pattern || str_contains($senderEmail, $pattern))) {
                return new ClassificationResult(
                    MessageClassification::Technical,
                    (float) config('classification.confidence.technical_sender', 0.95),
                    ['technical_sender:'.$pattern],
                );
            }

            if ($senderDomain !== null && ($senderDomain === $pattern || str_ends_with($senderDomain, '.'.$pattern) || str_contains($senderDomain, $pattern))) {
                return new ClassificationResult(
                    MessageClassification::Technical,
                    (float) config('classification.confidence.technical_sender', 0.95),
                    ['technical_sender_domain:'.$pattern],
                );
            }
        }

        foreach ($this->activeMatchingRules() as $rule) {
            foreach (EmailAddress::normalizeList($rule->technical_sources) as $source) {
                if ($source === '') {
                    continue;
                }
                if ($this->sourceMatchesMessage($source, $senderEmail, $senderDomain, $subject, $haystack, $message)) {
                    return new ClassificationResult(
                        MessageClassification::Technical,
                        (float) config('classification.confidence.technical_project_source', 0.9),
                        ['project_technical_source:'.$source, 'project_id:'.$rule->project_id],
                    );
                }
            }
        }

        foreach (config('classification.technical_subject_patterns', []) as $pattern) {
            $pattern = (string) $pattern;
            if ($pattern !== '' && stripos($subject, $pattern) !== false) {
                return new ClassificationResult(
                    MessageClassification::Technical,
                    (float) config('classification.confidence.technical_pattern', 0.85),
                    ['technical_subject_pattern:'.$pattern],
                );
            }
        }

        foreach (config('classification.technical_body_patterns', []) as $pattern) {
            $pattern = (string) $pattern;
            if ($pattern !== '' && stripos($body, $pattern) !== false) {
                return new ClassificationResult(
                    MessageClassification::Technical,
                    (float) config('classification.confidence.technical_pattern', 0.85),
                    ['technical_body_pattern:'.$pattern],
                );
            }
        }

        return null;
    }

    private function matchNewsletter(Message $message): ?ClassificationResult
    {
        $headers = $this->normalizedHeaders($message);

        if (config('classification.newsletter_header_hints', true)) {
            if ($this->headerPresent($headers, 'list-unsubscribe')) {
                return new ClassificationResult(
                    MessageClassification::Newsletter,
                    (float) config('classification.confidence.newsletter_header', 0.95),
                    ['header:list-unsubscribe'],
                );
            }

            $precedence = strtolower((string) ($this->headerValue($headers, 'precedence') ?? ''));
            if (in_array($precedence, ['bulk', 'list', 'junk'], true)) {
                return new ClassificationResult(
                    MessageClassification::Newsletter,
                    (float) config('classification.confidence.newsletter_header', 0.95),
                    ['header:precedence:'.$precedence],
                );
            }
        }

        $senderEmail = EmailAddress::extract($message->sender) ?? '';
        foreach (config('classification.newsletter_senders', []) as $pattern) {
            $pattern = strtolower(trim((string) $pattern));
            if ($pattern !== '' && str_contains($senderEmail, $pattern)) {
                return new ClassificationResult(
                    MessageClassification::Newsletter,
                    (float) config('classification.confidence.newsletter_pattern', 0.8),
                    ['newsletter_sender:'.$pattern],
                );
            }
        }

        // Plain-text mail often wraps URLs in <...>; strip_tags would erase unsubscribe evidence.
        $raw = preg_replace('~<((?:https?|mailto):[^<>\s]+)>~iu', '$1', (string) $message->body) ?? (string) $message->body;
        $raw = preg_replace('~<a\b[^>]*href=[\"\']([^\"\']+)[\"\'][^>]*>(.*?)</a>~isu', '$2 ($1)', $raw) ?? $raw;
        $body = app(EmailLatestReplyExtractor::class)->latest($raw, 20000);
        $subscriptionEvidence = preg_match('~https?://[^\s<>]*(?:unsubscribe|unsub|отпис)[^\s<>]*~iu', $body) === 1
            || preg_match('/(?:отписаться\s+от\s+(?:рассылки|подписки)|unsubscribe\s+(?:from|here)|отказаться\s+от\s+рассылки)/iu', $body) === 1;
        foreach (config('classification.newsletter_body_patterns', []) as $pattern) {
            $pattern = (string) $pattern;
            if (in_array(mb_strtolower($pattern), ['отписаться', 'unsubscribe', 'list-unsubscribe'], true) && ! $subscriptionEvidence) {
                continue;
            }
            if ($pattern !== '' && stripos($body, $pattern) !== false) {
                return new ClassificationResult(
                    MessageClassification::Newsletter,
                    (float) config('classification.confidence.newsletter_pattern', 0.8),
                    ['newsletter_body_pattern:'.$pattern],
                );
            }
        }

        return null;
    }

    private function newsletterMayOverrideTechnical(Message $message): bool
    {
        if (preg_match('/(?:дайджест|еженедельное обновление|weekly digest)/iu', (string) $message->subject)) {
            return true;
        }
        $domain = EmailAddress::domain($message->sender);
        foreach (config('classification.newsletter_precedence_domains', []) as $vendor) {
            if ($domain !== null && ($domain === $vendor || str_ends_with($domain, '.'.$vendor))) {
                return true;
            }
        }

        return false;
    }

    private function hasTrackerContext(Message $message): bool
    {
        if (app(ProjectTaskKeyExtractor::class)->extract($message) !== null) {
            return true;
        }
        // Weekly work digests may link several tickets without naming one in their subject.
        $body = (string) $message->body;
        $senderDomain = EmailAddress::domain($message->sender) ?? '';
        if (($senderDomain === 'atlassian.net' || str_ends_with($senderDomain, '.atlassian.net'))
            && preg_match('~https?://[a-z0-9.-]+\.atlassian\.net/browse/[A-Z][A-Z0-9]+-\d+~u', $body)) {
            return true;
        }
        foreach (config('mail_routing.redmine_hosts', []) as $host) {
            if (preg_match('~https?://'.preg_quote($host, '~').'/issues/\d+~u', $body)) {
                return true;
            }
        }

        return false;
    }

    private function matchPersonal(Message $message): ?ClassificationResult
    {
        $emails = EmailAddress::normalizeList(config('classification.personal_emails', []));
        $domains = EmailAddress::normalizeList(config('classification.personal_domains', []));

        if ($emails === [] && $domains === []) {
            return null;
        }

        $senderEmail = EmailAddress::extract($message->sender);
        $senderDomain = EmailAddress::domain($message->sender);

        if ($senderEmail !== null && in_array($senderEmail, $emails, true)) {
            return new ClassificationResult(
                MessageClassification::Personal,
                (float) config('classification.confidence.personal', 0.85),
                ['personal_email:'.$senderEmail],
            );
        }

        if ($senderDomain !== null && in_array($senderDomain, $domains, true)) {
            return new ClassificationResult(
                MessageClassification::Personal,
                (float) config('classification.confidence.personal', 0.85),
                ['personal_domain:'.$senderDomain],
            );
        }

        return null;
    }

    private function matchClient(Message $message): ?ClassificationResult
    {
        $senderDomain = EmailAddress::domain($message->sender);
        $subject = (string) ($message->subject ?? '');
        $body = (string) ($message->body ?? '');
        $participantEmails = $this->participantEmails($message);

        foreach ($this->activeMatchingRules() as $rule) {
            $clientEmails = EmailAddress::normalizeList($rule->client_emails);
            $staffEmails = EmailAddress::normalizeList($rule->staff_emails);
            $domains = EmailAddress::normalizeList($rule->domains);

            foreach ($participantEmails as $email) {
                if (in_array($email, $clientEmails, true) || in_array($email, $staffEmails, true)) {
                    return new ClassificationResult(
                        MessageClassification::Client,
                        (float) config('classification.confidence.client_email', 0.92),
                        ['project_email_match:'.$email, 'project_id:'.$rule->project_id],
                    );
                }
            }

            if ($senderDomain !== null && in_array($senderDomain, $domains, true)) {
                return new ClassificationResult(
                    MessageClassification::Client,
                    (float) config('classification.confidence.client_domain', 0.85),
                    ['project_domain_match:'.$senderDomain, 'project_id:'.$rule->project_id],
                );
            }

            foreach ($rule->subject_patterns ?? [] as $pattern) {
                if ($this->patternMatches((string) $pattern, $subject)) {
                    return new ClassificationResult(
                        MessageClassification::Client,
                        (float) config('classification.confidence.client_subject', 0.78),
                        ['project_subject_pattern:'.$pattern, 'project_id:'.$rule->project_id],
                    );
                }
            }

            foreach ($rule->keywords ?? [] as $keyword) {
                $keyword = trim((string) $keyword);
                if ($keyword === '') {
                    continue;
                }
                if (stripos($subject, $keyword) !== false || stripos($body, $keyword) !== false) {
                    return new ClassificationResult(
                        MessageClassification::Client,
                        (float) config('classification.confidence.client_keyword', 0.7),
                        ['project_keyword:'.$keyword, 'project_id:'.$rule->project_id],
                    );
                }
            }
        }

        return null;
    }

    /**
     * @return Collection<int, ProjectMatchingRule>
     */
    private function activeMatchingRules()
    {
        return Project::query()
            ->where('status', ProjectStatus::Active)
            ->with('matchingRule')
            ->get()
            ->map(fn (Project $project) => $project->matchingRule)
            ->filter();
    }

    /**
     * @return list<string>
     */
    private function participantEmails(Message $message): array
    {
        return array_values(array_unique(array_merge(
            EmailAddress::extractMany($message->sender),
            EmailAddress::extractMany($message->recipients),
            EmailAddress::extractMany($message->cc),
        )));
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizedHeaders(Message $message): array
    {
        $headers = $message->headers ?? [];
        if (! is_array($headers)) {
            return [];
        }

        $normalized = [];
        foreach ($headers as $key => $value) {
            $normalized[strtolower((string) $key)] = $value;
        }

        return $normalized;
    }

    private function headerPresent(array $headers, string $name): bool
    {
        $value = $this->headerValue($headers, $name);

        return $value !== null && trim((string) $value) !== '';
    }

    private function headerValue(array $headers, string $name): mixed
    {
        return $headers[strtolower($name)] ?? null;
    }

    private function sourceMatchesMessage(
        string $source,
        ?string $senderEmail,
        ?string $senderDomain,
        string $subject,
        string $haystack,
        Message $message,
    ): bool {
        if ($senderEmail !== null && ($senderEmail === $source || str_contains($senderEmail, $source))) {
            return true;
        }

        if ($senderDomain !== null && str_contains($senderDomain, $source)) {
            return true;
        }

        if (stripos($subject, $source) !== false || stripos($haystack, $source) !== false) {
            return true;
        }

        foreach ($this->normalizedHeaders($message) as $value) {
            if (is_string($value) && stripos($value, $source) !== false) {
                return true;
            }
        }

        return false;
    }

    private function patternMatches(string $pattern, string $subject): bool
    {
        $pattern = trim($pattern);
        if ($pattern === '') {
            return false;
        }

        if (strlen($pattern) >= 2 && $pattern[0] === '/' && str_ends_with($pattern, '/')) {
            return @preg_match($pattern, $subject) === 1;
        }

        if (str_contains($pattern, '*') || str_contains($pattern, '?')) {
            $regex = '/^'.str_replace(['\\*', '\\?'], ['.*', '.'], preg_quote($pattern, '/')).'$/iu';

            return @preg_match($regex, $subject) === 1;
        }

        return stripos($subject, $pattern) !== false;
    }
}
