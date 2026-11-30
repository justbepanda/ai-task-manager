<?php

namespace Tests\Feature;

use App\Domain\Projects\AutoAssignProjectViaLlm;
use App\Hermes\Contracts\LlmProvider;
use App\Models\AppSetting;
use App\Models\Message;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

class AsproTenantRoutingTest extends TestCase
{
    use RefreshDatabase;

    public function test_high_confidence_workspace_only_match_is_rejected(): void
    {
        $project = Project::factory()->create(['name' => 'Планоплан.квартира']);
        $this->provider(['project_id' => $project->id]);
        $mail = $this->mail('Согласовано в ветке https://planoplan.aspro.cloud/_module/task/view/task/44110?comment=1');
        $this->assertNull(app(AutoAssignProjectViaLlm::class)->tryAssign($mail));
        $this->assertNull($mail->fresh()->project_id);
        $this->assertSame('shared_aspro_tenant_without_project_evidence', $mail->processingLogs()->latest('id')->first()->details['reason']);
    }

    public function test_workspace_name_cannot_create_a_project(): void
    {
        $this->provider(['project_id' => null, 'proposed_name' => 'Планоплан', 'proposed_aliases' => ['planoplan']]);
        $this->assertNull(app(AutoAssignProjectViaLlm::class)->tryAssign($this->mail('Согласовано https://planoplan.aspro.cloud/_module/task/view/task/1')));
        $this->assertSame(0, Project::count());
    }

    public function test_explicit_client_name_outside_the_link_remains_valid(): void
    {
        $project = Project::factory()->create(['name' => 'Планоплан.квартира']);
        $this->provider(['project_id' => $project->id]);
        $result = app(AutoAssignProjectViaLlm::class)->tryAssign($this->mail('Проект Планоплан.квартира: согласовано https://planoplan.aspro.cloud/_module/task/view/task/1'));
        $this->assertSame($project->id, $result['project']->id);
    }

    public function test_other_client_is_not_blocked_by_shared_workspace_links(): void
    {
        $project = Project::factory()->create(['name' => 'RBI']);
        $this->provider(['project_id' => $project->id]);
        $result = app(AutoAssignProjectViaLlm::class)->tryAssign($this->mail('RBI согласовал https://planoplan.aspro.cloud/_module/task/view/task/1'));
        $this->assertSame($project->id, $result['project']->id);
    }

    public function test_client_name_inside_link_query_is_not_independent_evidence(): void
    {
        $project = Project::factory()->create(['name' => 'Планоплан.квартира']);
        $this->provider(['project_id' => $project->id]);
        $this->assertNull(app(AutoAssignProjectViaLlm::class)->tryAssign($this->mail('Согласовано https://planoplan.aspro.cloud/_module/task/view/task/1?name='.rawurlencode('Планоплан.квартира'))));
    }

    private function provider(array $payload): void
    {
        Queue::fake();
        AppSetting::current()->update(['auto_assign_projects_llm' => true, 'auto_assign_llm_confidence_threshold' => 0.9]);
        $payload = array_merge(['confidence' => 0.99, 'unmatched' => false, 'reason' => 'Источник planoplan.aspro.cloud'], $payload);
        $this->mock(LlmProvider::class, function (MockInterface $mock) use ($payload): void {
            $mock->shouldReceive('completeJson')->once()->andReturn($payload);
            $mock->shouldReceive('lastModel')->zeroOrMoreTimes()->andReturn('test');
        });
    }

    private function mail(string $body): Message
    {
        return Message::factory()->create(['source' => 'yandex', 'sender' => 'notifications@aspro.cloud',
            'subject' => 'Уведомление Исправление тех. ошибок', 'body' => $body,
            'project_id' => null, 'classification' => 'technical', 'processing_status' => 'needs_manual']);
    }
}
