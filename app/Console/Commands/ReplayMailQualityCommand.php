<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\AI\Services\AnalyzeMessage;
use App\Domain\Events\ApplyProjectEventService;
use App\Domain\Mail\ResetMailProjectAssignments;
use App\Hermes\ProcessIncomingMessage;
use App\Jobs\AnalyzeMessageJob;
use App\Models\AppSetting;
use App\Models\Event;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectTask;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;

class ReplayMailQualityCommand extends Command
{
    protected $signature = 'mail:replay-quality {--limit=100} {--offset=0} {--reset-projects} {--reset-selected} {--backup=} {--run=}';

    protected $description = 'Replay latest real mail chronologically, with a private snapshot and arrival isolation';

    public function handle(ResetMailProjectAssignments $reset, ProcessIncomingMessage $pipeline, ApplyProjectEventService $apply): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $offset = max(0, (int) $this->option('offset'));
        $run = $this->option('run') ?: now()->format('Ymd-His');
        if (! preg_match('/^[A-Za-z0-9_-]+$/', $run)) {
            $this->error('Invalid run ID');

            return self::FAILURE;
        }
        $dir = storage_path('app/private/mail-replays/'.$run);
        if (is_dir($dir)) {
            $this->error('Run already exists');

            return self::FAILURE;
        }
        if ($this->option('reset-projects') && $this->option('reset-selected')) {
            $this->error('Choose one reset mode.');

            return self::FAILURE;
        }
        if (($this->option('reset-projects') || $this->option('reset-selected')) && (! is_file((string) $this->option('backup')) || filesize((string) $this->option('backup')) === 0)) {
            $this->error('Reset requires an existing nonempty SQL backup (--backup).');

            return self::FAILURE;
        }
        File::ensureDirectoryExists($dir, 0700);
        $sample = Message::query()->where('source', 'yandex')->with('project')->orderByDesc('received_at')->orderByDesc('id')->skip($offset)->limit($limit)->get()
            ->sortBy([['received_at', 'asc'], ['id', 'asc']])->values();
        $inputs = $sample->map(fn ($m) => ['id' => $m->id, 'subject' => $m->subject, 'body' => $m->body, 'sender' => $m->sender,
            'received_at' => $m->received_at?->toIso8601String(), 'conversation_id' => $m->conversation_id,
            'previous_project' => $m->project?->name, 'headers' => $m->headers])->all();
        $this->writeJson($dir.'/input.json', $inputs);
        $manifest = ['run' => $run, 'started_at' => now()->toIso8601String(), 'selection' => 'Yandex messages: offset '.$offset.', limit '.$limit.'; chronological replay', 'offset' => $offset,
            'message_ids' => $sample->modelKeys(), 'settings' => AppSetting::current()->toArray(),
            'content_digest_before' => $reset->contentDigest(), 'messages_before' => Message::query()->count(),
            'backup' => $this->option('backup'), 'initial_projects' => Project::query()->pluck('name', 'id')->all()];
        if ($this->option('reset-projects')) {
            $manifest['reset'] = $reset->reset();
        }
        if ($this->option('reset-selected')) {
            $manifest['reset'] = $reset->resetSelected($sample->modelKeys());
        }
        $this->writeJson($dir.'/manifest.json', $manifest);
        Bus::fake(); // Control all follow-on jobs; apply the produced event inline.
        $arrived = $this->option('reset-projects') ? [] : Message::query()->where('source', 'yandex')
            ->whereNotIn('id', $sample->modelKeys())->where('processing_status', '!=', 'pending')->pluck('id')->all();
        $manifest['initial_context_message_ids'] = $arrived;
        $manifest['context_mode'] = $this->option('reset-projects') ? 'cold_start' : 'previously_processed_mail';
        $this->writeJson($dir.'/manifest.json', $manifest);
        $scopes = Message::getAllGlobalScopes();
        Message::addGlobalScope('replay_arrivals', function ($query) use (&$arrived): void {
            $query->whereIn($query->qualifyColumn('id'), $arrived);
        });
        $rows = [];
        $handledFollowups = [];
        try {
            foreach ($sample as $index => $original) {
                $arrived[] = $original->id;
                $started = microtime(true);
                $error = null;
                try {
                    $result = $pipeline->handle(Message::query()->findOrFail($original->id));
                    if ($result->event !== null) {
                        $apply->handle($result->event);
                    }
                    foreach (Bus::dispatched(AnalyzeMessageJob::class) as $job) {
                        $key = spl_object_id($job);
                        if (isset($handledFollowups[$key])) {
                            continue;
                        }
                        $handledFollowups[$key] = true;
                        $before = Event::query()->where('message_id', $job->messageId)->pluck('id')->all();
                        $job->handle(app(AnalyzeMessage::class));
                        foreach (Event::query()->where('message_id', $job->messageId)->whereNotIn('id', $before)->get() as $event) {
                            $apply->handle($event);
                        }
                    }

                } catch (\Throwable $exception) {
                    $error = get_class($exception);
                    Message::query()->findOrFail($original->id)->update(['processing_status' => 'failed', 'processing_error' => $error]);
                }
                $message = Message::query()->with(['project', 'projectTask', 'events', 'processingLogs'])->findOrFail($original->id);
                $paths = $message->processingLogs->map(fn ($log) => ['step' => $log->step, 'status' => $log->status, 'details' => $log->details])->all();
                $row = ['n' => $index + 1, 'id' => $message->id, 'received_at' => $message->received_at?->toIso8601String(),
                    'subject' => $message->subject, 'classification' => $message->classification?->value,
                    'project_id' => $message->project_id, 'project' => $message->project?->name,
                    'task_id' => $message->project_task_id, 'task_source' => $message->projectTask?->source?->value,
                    'task_key' => $message->projectTask?->external_key, 'conversation_id' => $message->conversation_id,
                    'status' => $message->processing_status?->value, 'confidence' => $message->ai_confidence,
                    'summary' => $message->ai_summary, 'requires_manager' => $message->requires_manager,
                    'error' => $error ?? $message->processing_error, 'seconds' => round(microtime(true) - $started, 2), 'trace' => $paths];
                $rows[] = $row;
                file_put_contents($dir.'/results.jsonl', json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
                chmod($dir.'/results.jsonl', 0600);
                $this->line(($index + 1).'/'.$sample->count().' message='.$message->id.' class='.($row['classification'] ?? 'null').' project_id='.($message->project_id ?? 'null').' status='.$row['status']);
            }
        } finally {
            Message::setAllGlobalScopes($scopes);
        }
        // Keep arrival-time outcomes separately from the final state after propagation.
        $finalMessages = Message::query()->with(['project', 'projectTask'])->whereIn('id', $sample->modelKeys())->get()->keyBy('id');
        foreach ($rows as &$row) {
            $final = $finalMessages[$row['id']];
            $row['arrival_project_id'] = $row['project_id'];
            $row['arrival_project'] = $row['project'];
            $row['arrival_status'] = $row['status'];
            $row['project_id'] = $final->project_id;
            $row['project'] = $final->project?->name;
            $row['task_id'] = $final->project_task_id;
            $row['status'] = $final->processing_status?->value;
            $row['classification'] = $final->classification?->value;
            $row['task_source'] = $final->projectTask?->source?->value;
            $row['task_key'] = $final->projectTask?->external_key;
            $row['requires_manager'] = $final->requires_manager;
            $row['summary'] = $final->ai_summary;
            $row['error'] = $final->processing_error;
        }
        unset($row);
        $manifest['finished_at'] = now()->toIso8601String();
        $manifest['content_digest_after'] = $reset->contentDigest();
        $manifest['original_content_preserved'] = $manifest['content_digest_before'] === $manifest['content_digest_after'];
        $manifest['messages_after'] = Message::query()->count();
        $manifest['final_projects'] = Project::query()->pluck('name', 'id')->all();
        $manifest['tasks_after'] = ProjectTask::query()->count();
        $this->writeJson($dir.'/manifest.json', $manifest);
        $this->writeJson($dir.'/results.json', $rows);
        $this->info('Report: '.$dir);
        $this->info('Original messages unchanged: '.($manifest['original_content_preserved'] ? 'yes' : 'NO'));

        return $manifest['original_content_preserved'] ? self::SUCCESS : self::FAILURE;
    }

    private function writeJson(string $path, array $data): void
    {
        File::put($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        chmod($path, 0600);
    }
}
