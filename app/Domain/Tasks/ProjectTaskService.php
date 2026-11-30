<?php

declare(strict_types=1);

namespace App\Domain\Tasks;

use App\Enums\ProjectTaskSource;
use App\Enums\ProjectTaskStatus;
use App\Enums\TaskWorkflowStatus;
use App\Models\ProjectTask;
use Illuminate\Support\Str;

final class ProjectTaskService
{
    public function __construct(
        private readonly TaskWorkflowService $workflow,
    ) {}

    public function createManual(?int $projectId, string $title, TaskWorkflowStatus $status): ProjectTask
    {
        $task = new ProjectTask([
            'project_id' => $projectId,
            'source' => ProjectTaskSource::Manual,
            'external_key' => 'manual:'.Str::uuid()->toString(),
            'title' => trim($title),
            'status' => ProjectTaskStatus::Open,
            'workflow_status' => $status,
            'workflow_locked' => true,
            'closed_at' => $status === TaskWorkflowStatus::Closed ? now() : null,
        ]);
        $task->save();

        return $task;
    }

    public function setWorkflow(ProjectTask $task, TaskWorkflowStatus $status): void
    {
        $this->workflow->setManual($task, $status);
    }
}
