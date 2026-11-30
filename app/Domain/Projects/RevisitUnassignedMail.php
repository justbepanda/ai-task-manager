<?php

declare(strict_types=1);

namespace App\Domain\Projects;

use App\Domain\Classification\ClassifyAndMatchMessage;
use App\Domain\Tasks\ResolveOrCreateProjectTask;
use App\Jobs\AnalyzeMessageJob;
use App\Models\Message;

class RevisitUnassignedMail
{
    public function handle(): void
    {
        $messages = Message::query()->where('source', 'yandex')->whereNull('project_id')
            ->whereIn('classification', ['client', 'site_lead', 'unknown', 'technical'])
            ->whereIn('processing_status', ['classified', 'needs_manual'])
            ->whereDoesntHave('analysisCorrections', fn ($q) => $q->whereIn('field', ['project_id', 'project_task_id']))
            ->orderBy('received_at')->limit((int) config('mail_routing.revisit_limit', 200))->get();
        foreach ($messages as $message) {
            if (app(ProjectMatcher::class)->match($message)->projectId === null) {
                continue;
            }
            $result = app(ClassifyAndMatchMessage::class)->handle($message);
            $fresh = $result['message'];
            if ($fresh->project_id === null) {
                continue;
            }
            app(ResolveOrCreateProjectTask::class)->handle($fresh);
            AnalyzeMessageJob::dispatch($fresh->id)->afterCommit();
        }
    }
}
