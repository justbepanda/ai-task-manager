<?php

declare(strict_types=1);

namespace App\Domain\Projects;

use App\Domain\Tasks\MailSubjectGroupKey;
use App\Domain\Tasks\ProjectTaskKeyExtractor;
use App\Enums\MessageClassification;
use App\Enums\ProjectStatus;
use App\Models\AppSetting;
use App\Models\Message;
use App\Models\ProcessingLog;
use App\Models\Project;
use App\Models\ProjectTask;
use App\Support\EmailAddress;
use App\Support\MailRoutingText;
use App\Support\ProjectNameNormalizer;

class ConfirmedMailProject
{
    public function identity(Message $message): ?array
    {
        if ($message->source?->value !== 'yandex' || app(RedmineSubjectProjectExtractor::class)->appliesTo($message)) {
            return null;
        }
        $subject = MailSubjectGroupKey::stripPrefixes((string) $message->subject);
        $text = MailRoutingText::projectRoutingText($message->subject.' '.$message->body);
        preg_match_all('/(?<![\w@])(?:https?:\/\/)?((?:[a-z0-9-]+\.)+[a-z]{2,})(?::\d+)?(?:[\/\s#?]|$)/iu', $text, $matches);
        $hosts = array_map('strtolower', $matches[1] ?? []);
        $sender = EmailAddress::domain($message->sender);
        if ($sender !== null) {
            $hosts[] = strtolower($sender);
        }
        $found = [];
        $trackerIdentities = [];
        $linkedJiraSpace = app(ProjectTaskKeyExtractor::class)->extract($message) === null
            ? $this->linkedJiraSpace($sender, $text) : null;
        foreach (config('mail_routing.identities', []) as $identity) {
            foreach ($identity['domains'] ?? [] as $domain) {
                foreach ($hosts as $host) {
                    if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                        $found[$identity['name']] = $identity;
                    }
                }
            }
            $jiraHosts = array_map('strtolower', $identity['jira_hosts'] ?? []);
            if ($linkedJiraSpace !== null
                && in_array($linkedJiraSpace, $identity['jira_keys'] ?? [], true)
                && ($jiraHosts === [] || in_array($sender, $jiraHosts, true))) {
                $trackerIdentities[$identity['name']] = $identity;
            }
            if (preg_match('/^\[jira\]/iu', $subject)
                && ($jiraHosts === [] || array_intersect($hosts, $jiraHosts) !== [])) {
                foreach ($identity['jira_keys'] ?? [] as $key) {
                    if (preg_match('/\b'.preg_quote($key, '/').'-\d+\b/u', $subject)) {
                        $trackerIdentities[$identity['name']] = $identity;
                    }
                }
            }
        }

        // Tracker ownership is authoritative; referenced websites may be demo clients.
        if ($trackerIdentities !== []) {
            return count($trackerIdentities) === 1 ? array_values($trackerIdentities)[0] : null;
        }

        return count($found) === 1 ? array_values($found)[0] : null;
    }

    /** A digest may identify a project, but never an arbitrary first task. */
    private function linkedJiraSpace(?string $senderDomain, string $text): ?string
    {
        if (! in_array($senderDomain, config('mail_routing.jira_hosts', []), true)) {
            return null;
        }
        $spaces = [];
        foreach (MailRoutingText::urls($text) as $url) {
            $parts = parse_url($url);
            if (! is_array($parts) || strtolower($parts['host'] ?? '') !== $senderDomain) {
                continue;
            }
            if (preg_match('~^/browse/([A-Z][A-Z0-9_]*)-\d+/?$~i', $parts['path'] ?? '', $match)) {
                $spaces[strtoupper($match[1])] = true;
            }
        }

        return count($spaces) === 1 ? array_key_first($spaces) : null;
    }

    public function existing(Message $message): ?Project
    {
        if ($message->source?->value !== 'yandex') {
            return null;
        }
        $identity = $this->identity($message);
        if ($identity !== null) {
            $matches = Project::query()->where('status', ProjectStatus::Active)->get()->filter(function ($project) use ($identity): bool {
                foreach (array_merge([$identity['name']], $identity['aliases'] ?? []) as $alias) {
                    if (ProjectNameNormalizer::equals($project->name, $alias)) {
                        return true;
                    }
                }

                return false;
            });

            return $matches->count() === 1 ? $matches->first() : null;
        }
        // Only uniquely matching tracker work titles can identify an Aspro project.
        if (! preg_match('/^Уведомление\s+(?:Задача:\s*)?(.+)$/ui', MailSubjectGroupKey::stripPrefixes((string) $message->subject), $match)) {
            return null;
        }
        if (preg_match('/^Страница\s+проекта\s+["«]([^"»]+)["»]/iu', $match[1], $entity)) {
            $entity = MailSubjectGroupKey::normalizeTitle($entity[1]);
            if (mb_strlen($entity) >= 8 && count(preg_split('/\s+/u', $entity) ?: []) >= 2) {
                $owners = ProjectTask::query()->whereIn('source', ['redmine', 'jira'])->whereNotNull('project_id')
                    ->whereHas('project', fn ($q) => $q->where('status', ProjectStatus::Active))
                    ->get(['project_id', 'title'])
                    ->filter(fn ($task) => preg_match('/(?<![\p{L}\p{N}])'.preg_quote($entity, '/').'(?![\p{L}\p{N}])/u', MailSubjectGroupKey::normalizeTitle((string) $task->title)))
                    ->pluck('project_id')->unique();
                if ($owners->isNotEmpty()) {
                    return $owners->count() === 1 ? Project::find($owners->first()) : null;
                }
            }
        }
        $terms = $this->terms($match[1]);
        if (count($terms) < 2) {
            return null;
        }
        $projects = [];
        foreach (ProjectTask::query()->whereIn('source', ['redmine', 'jira'])->whereNotNull('project_id')->get(['project_id', 'title']) as $task) {
            $other = $this->terms((string) $task->title);
            if (count($other) < 2) {
                continue;
            }
            $common = count(array_intersect($terms, $other));
            if ($common >= 2 && $common === min(count($terms), count($other)) && $common / max(count($terms), count($other)) >= 0.65) {
                $projects[$task->project_id] = true;
            }
        }

        return count($projects) === 1 ? Project::query()->where('status', ProjectStatus::Active)->find(array_key_first($projects)) : null;
    }

    public function createIfConfirmed(Message $message, MessageClassification $classification): ?Project
    {
        if (! in_array($classification, [MessageClassification::Client, MessageClassification::SiteLead, MessageClassification::Unknown, MessageClassification::Technical], true)
            || ! AppSetting::current()->auto_create_projects || AppSetting::current()->auto_create_confidence_threshold > 0.99) {
            return null;
        }
        $identity = $this->identity($message);
        if ($identity === null) {
            return null;
        }
        if ($project = $this->existing($message)) {
            return $project;
        }
        // Do not create another canonical identity when multiple existing projects conflict.
        foreach (Project::query()->get(['name']) as $candidate) {
            foreach ($identity['aliases'] ?? [] as $alias) {
                if (ProjectNameNormalizer::equals($candidate->name, $alias)) {
                    return null;
                }
            }
        }
        $project = app(ProjectService::class)->create(['name' => $identity['name'], 'status' => ProjectStatus::Active,
            'description' => 'Подтверждённый почтовый источник', 'keywords' => $identity['aliases'] ?? [], 'domains' => $identity['domains'] ?? []]);
        ProcessingLog::query()->create(['message_id' => $message->id, 'step' => 'project_auto_created', 'status' => 'ok',
            'details' => ['project_id' => $project->id, 'name' => $project->name, 'source' => 'confirmed_mail_identity', 'confidence' => 0.99]]);

        return $project;
    }

    private function terms(string $title): array
    {
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(MailRoutingText::compact($title))) ?: [];
        $stop = ['новый', 'новая', 'новое', 'блок', 'задача', 'сайт', 'сайте', 'вывод', 'проект', 'работа', 'нужно', 'добавить'];

        return array_values(array_unique(array_map(fn ($token) => mb_substr($token, 0, 6), array_filter($tokens, fn ($token) => mb_strlen($token) >= 5 && ! in_array($token, $stop, true)))));
    }
}
