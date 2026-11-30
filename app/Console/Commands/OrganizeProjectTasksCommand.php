<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Projects\ProjectMemoryService;
use App\Domain\Tasks\GroupMessagesBySubject;
use App\Domain\Tasks\ResolveOrCreateProjectTask;
use App\Domain\Tasks\TaskWorkflowService;
use App\Enums\MessageClassification;
use App\Enums\ProjectTaskSource;
use App\Enums\TaskWorkflowStatus;
use App\Models\Message;
use App\Models\Project;
use App\Models\ProjectTask;
use Illuminate\Console\Command;

class OrganizeProjectTasksCommand extends Command
{
    protected $signature = 'tasks:organize {--skip-resolve : Do not re-link every message before grouping}';

    protected $description = 'Group Redmine/Aspro/same-subject mail into tasks, refresh workflow, seed project memory from existing letters';

    public function handle(
        ResolveOrCreateProjectTask $resolver,
        GroupMessagesBySubject $grouper,
        TaskWorkflowService $workflow,
        ProjectMemoryService $memory,
    ): int {
        $this->line('До: задач '.$this->taskSummary());

        if (! $this->option('skip-resolve')) {
            $linked = 0;
            $seen = 0;
            Message::query()
                ->where(function ($q): void {
                    $q->whereNull('classification')
                        ->orWhere('classification', '!=', MessageClassification::Ignored->value);
                })
                ->orderBy('id')
                ->chunkById(100, function ($messages) use ($resolver, &$linked, &$seen): void {
                    foreach ($messages as $message) {
                        $seen++;
                        if ($resolver->handle($message) !== null) {
                            $linked++;
                        }
                    }
                });
            $this->line("Привязка писем: обработано {$seen}, с задачей {$linked}");
        }

        $grouped = $grouper->handle();
        $this->line('Группы одинаковых тем: '.$grouped['groups'].', перенесено писем: '.$grouped['moved']);

        $refreshed = 0;
        ProjectTask::query()->orderBy('id')->chunkById(100, function ($tasks) use ($workflow, &$refreshed): void {
            foreach ($tasks as $task) {
                $workflow->refreshFromLatest($task);
                $refreshed++;
            }
        });
        $this->line('Статусы обновлены у задач: '.$refreshed);

        $facts = 0;
        Project::query()->orderBy('id')->each(function (Project $project) use ($memory, &$facts): void {
            $facts += $memory->backfillFromMessages($project);
        });
        $this->line('Новых фактов памяти: '.$facts);

        $orphanIds = ProjectTask::query()
            ->where('source', '!=', ProjectTaskSource::Manual->value)
            ->whereDoesntHave('messages')
            ->pluck('id');
        $deleted = 0;
        ProjectTask::query()->whereIn('id', $orphanIds)->orderBy('id')->each(function (ProjectTask $task) use (&$deleted): void {
            $task->executors()->detach();
            $task->delete();
            $deleted++;
        });
        $this->line('Пустых задач удалено: '.$deleted);

        $this->line('После: задач '.$this->taskSummary());
        $this->table(
            ['Статус', 'Задач'],
            collect(TaskWorkflowStatus::cases())->map(fn (TaskWorkflowStatus $status) => [
                $status->label(),
                (string) ProjectTask::query()->where('workflow_status', $status->value)->count(),
            ])->all(),
        );

        $top = ProjectTask::query()
            ->withCount('messages')
            ->orderByDesc('messages_count')
            ->limit(8)
            ->get();
        $this->table(
            ['ID', 'Источник', 'Писем', 'Статус', 'Название'],
            $top->map(fn (ProjectTask $task) => [
                (string) $task->id,
                $task->source->value,
                (string) $task->messages_count,
                $task->workflow_status?->label() ?? '—',
                mb_substr((string) ($task->title ?: $task->external_key), 0, 80),
            ])->all(),
        );

        return self::SUCCESS;
    }

    private function taskSummary(): string
    {
        $parts = ['всего '.ProjectTask::query()->count()];
        foreach (ProjectTaskSource::cases() as $source) {
            $parts[] = $source->value.' '.ProjectTask::query()->where('source', $source->value)->count();
        }

        return implode(', ', $parts);
    }
}
