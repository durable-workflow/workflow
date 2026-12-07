<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Fixtures\V2\TestGreetingWorkflow;
use Tests\TestCase;
use Workflow\V2\Contracts\ActivityTaskBridge;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Support\ActivityAttemptClaimToken;
use Workflow\V2\Webhooks;
use Workflow\V2\WorkflowStub;

/**
 * Remote activity-attempt settlement is bound to the claim that created the
 * attempt: only the caller holding that claim's token can complete, fail, or
 * renew it.
 */
final class V2ActivityAttemptClaimBindingTest extends TestCase
{
    private const DEPLOYMENT_TOKEN = 'shared-deployment-token';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'workflows.webhook_auth.method' => 'token',
            'workflows.webhook_auth.token.token' => self::DEPLOYMENT_TOKEN,
        ]);

        Queue::fake();

        Webhooks::routes([TestGreetingWorkflow::class]);
    }

    public function testClaimReturnsAnOpaqueTokenThatNoOtherProjectionCarries(): void
    {
        [$workflow, $attemptId, $claimToken] = $this->claimFirstActivity('claim-token-projection');

        $this->assertIsString($claimToken);
        $this->assertGreaterThanOrEqual(43, strlen($claimToken));
        $this->assertTrue(ActivityAttemptClaimToken::matches($attemptId, $claimToken));

        $status = $this->getJson("/webhooks/activity-attempts/{$attemptId}", $this->headers())
            ->assertOk();
        $this->assertStringNotContainsString($claimToken, (string) $status->getContent());

        $workflowTaskId = WorkflowTask::query()
            ->where('workflow_run_id', $workflow->runId())
            ->where('task_type', TaskType::Workflow->value)
            ->value('id');
        $history = $this->getJson("/webhooks/workflow-tasks/{$workflowTaskId}/history", $this->headers())
            ->assertOk();
        $this->assertStringNotContainsString($claimToken, (string) $history->getContent());

        foreach (WorkflowHistoryEvent::query()->where('workflow_run_id', $workflow->runId())->get() as $event) {
            $this->assertStringNotContainsString($claimToken, (string) json_encode($event->payload));
        }
    }

    public function testUnavailableClaimConfigurationDoesNotConsumeReadyWork(): void
    {
        $workflow = WorkflowStub::make(TestGreetingWorkflow::class, 'claim-token-unavailable');
        $workflow->start('Taylor');
        $task = $this->stageFirstActivityTask($workflow);
        $path = "/webhooks/activity-tasks/{$task->id}/claim";
        $request = [
            'lease_owner' => 'remote-worker-1',
        ];

        $key = config('app.key');
        config([
            'app.key' => '',
        ]);
        $this->postJson($path, $request, $this->headers())
            ->assertStatus(503)
            ->assertExactJson([
                'claimed' => false,
                'reason' => 'claim_token_unavailable',
            ]);
        config([
            'app.key' => $key,
        ]);
        $this->assertSame(TaskStatus::Ready, $task->refresh()->status);
        $this->assertFalse(ActivityAttempt::query()->where('workflow_task_id', $task->id)->exists());

        $bridge = $this->app->make(ActivityTaskBridge::class);
        $this->mock(ActivityTaskBridge::class)->shouldNotReceive('claimStatus');
        $this->postJson($path, $request, $this->headers())
            ->assertStatus(501)
            ->assertExactJson([
                'claimed' => false,
                'reason' => 'claim_bound_bridge_unavailable',
            ]);
        $this->app->instance(ActivityTaskBridge::class, $bridge);
        $this->assertSame(TaskStatus::Ready, $task->refresh()->status);
        $this->assertFalse(ActivityAttempt::query()->where('workflow_task_id', $task->id)->exists());

        $this->postJson($path, $request, $this->headers())
            ->assertOk()
            ->assertJsonPath('claimed', true);
    }

    public function testOnlyTheClaimTokenHolderCanCompleteTheAttempt(): void
    {
        [$workflow, $attemptId, $claimToken] = $this->claimFirstActivity('claim-token-complete');

        $this->postJson("/webhooks/activity-attempts/{$attemptId}/complete", [
            'result' => 'unbound',
        ], $this->headers())->assertStatus(422)
            ->assertJsonValidationErrors('claim_token');

        $historyBefore = $this->historyCount($workflow);

        $refused = $this->postJson("/webhooks/activity-attempts/{$attemptId}/complete", [
            'result' => 'not the claim holder',
            'claim_token' => ActivityAttemptClaimToken::issue((string) Str::ulid()),
        ], $this->headers());

        $refused->assertStatus(409)
            ->assertJsonPath('recorded', false)
            ->assertJsonPath('reason', 'claim_mismatch')
            ->assertJsonPath('next_task_id', null);
        $this->assertSame($historyBefore, $this->historyCount($workflow));
        $this->assertSame('running', ActivityAttempt::query()->findOrFail($attemptId)->status->value);

        $complete = $this->postJson("/webhooks/activity-attempts/{$attemptId}/complete", [
            'result' => 'Hello, Taylor!',
            'claim_token' => $claimToken,
        ], $this->headers());

        $complete->assertOk()
            ->assertJsonPath('recorded', true)
            ->assertJsonPath('reason', null);

        $this->app->call([new RunWorkflowTask($complete->json('next_task_id')), 'handle']);
        $workflow->refresh();

        $this->assertTrue($workflow->completed());
        $this->assertSame('Hello, Taylor!', $workflow->output()['greeting']);
    }

    public function testOnlyTheClaimTokenHolderCanFailTheAttempt(): void
    {
        [$workflow, $attemptId, $claimToken] = $this->claimFirstActivity('claim-token-fail');
        $failure = [
            'message' => 'remote failure',
            'type' => 'RemoteFailure',
            'non_retryable' => true,
        ];

        $historyBefore = $this->historyCount($workflow);

        $this->postJson("/webhooks/activity-attempts/{$attemptId}/fail", [
            'failure' => $failure,
        ], $this->headers())->assertStatus(422)
            ->assertJsonValidationErrors('claim_token');

        $this->postJson("/webhooks/activity-attempts/{$attemptId}/fail", [
            'failure' => $failure,
            'claim_token' => 'not-a-claim-token',
        ], $this->headers())
            ->assertStatus(409)
            ->assertJsonPath('recorded', false)
            ->assertJsonPath('reason', 'claim_mismatch');

        $this->assertSame($historyBefore, $this->historyCount($workflow));
        $this->assertSame('running', ActivityAttempt::query()->findOrFail($attemptId)->status->value);
        $this->assertFalse($workflow->refresh()->failed());

        $this->postJson("/webhooks/activity-attempts/{$attemptId}/fail", [
            'failure' => $failure,
            'claim_token' => $claimToken,
        ], $this->headers())
            ->assertOk()
            ->assertJsonPath('recorded', true);

        $this->assertSame('failed', ActivityAttempt::query()->findOrFail($attemptId)->status->value);
    }

    public function testOnlyTheClaimTokenHolderCanRenewTheAttempt(): void
    {
        [$workflow, $attemptId, $claimToken] = $this->claimFirstActivity('claim-token-heartbeat');
        $leaseBefore = ActivityAttempt::query()->findOrFail($attemptId)->lease_expires_at?->toJSON();
        $historyBefore = $this->historyCount($workflow);

        $this->travel(5)
            ->seconds();

        $this->postJson("/webhooks/activity-attempts/{$attemptId}/heartbeat", [
            'progress' => [
                'message' => 'unbound',
            ],
        ], $this->headers())->assertStatus(422)
            ->assertJsonValidationErrors('claim_token');

        $refused = $this->postJson("/webhooks/activity-attempts/{$attemptId}/heartbeat", [
            'claim_token' => 'not-a-claim-token',
            'progress' => [
                'message' => 'not the claim holder',
            ],
        ], $this->headers());

        $refused->assertStatus(409)
            ->assertJsonPath('can_continue', false)
            ->assertJsonPath('heartbeat_recorded', false)
            ->assertJsonPath('reason', 'claim_mismatch')
            ->assertJsonPath('lease_owner', null)
            ->assertJsonPath('workflow_run_id', null)
            ->assertJsonPath('workflow_task_id', null)
            ->assertJsonPath('lease_expires_at', null);

        $attempt = ActivityAttempt::query()->findOrFail($attemptId);
        $this->assertSame($leaseBefore, $attempt->lease_expires_at?->toJSON());
        $this->assertNull($attempt->last_heartbeat_at);
        $this->assertSame($historyBefore, $this->historyCount($workflow));

        $this->postJson("/webhooks/activity-attempts/{$attemptId}/heartbeat", [
            'claim_token' => $claimToken,
            'progress' => [
                'message' => 'claim holder',
            ],
        ], $this->headers())
            ->assertOk()
            ->assertJsonPath('can_continue', true)
            ->assertJsonPath('heartbeat_recorded', true)
            ->assertJsonPath('reason', null);

        $this->assertNotNull(ActivityAttempt::query()->findOrFail($attemptId)->last_heartbeat_at);
    }

    public function testAMismatchDoesNotRevealWhetherAnAttemptExists(): void
    {
        [, $attemptId] = $this->claimFirstActivity('claim-token-existence');
        $unknownAttemptId = (string) Str::ulid();

        $known = $this->postJson("/webhooks/activity-attempts/{$attemptId}/complete", [
            'result' => 'x',
            'claim_token' => 'not-a-claim-token',
        ], $this->headers());
        $unknown = $this->postJson("/webhooks/activity-attempts/{$unknownAttemptId}/complete", [
            'result' => 'x',
            'claim_token' => 'not-a-claim-token',
        ], $this->headers());

        $known->assertStatus(409)
            ->assertJsonPath('reason', 'claim_mismatch');
        $unknown->assertStatus(409)
            ->assertJsonPath('reason', 'claim_mismatch');
        $this->assertSame($known->json(), $unknown->json());
    }

    public function testATokenIsBoundToItsOwnAttempt(): void
    {
        [, $firstAttemptId, $firstToken] = $this->claimFirstActivity('claim-token-binding-a');
        [, $secondAttemptId, $secondToken] = $this->claimFirstActivity('claim-token-binding-b');

        $this->assertNotSame($firstToken, $secondToken);

        $this->postJson("/webhooks/activity-attempts/{$secondAttemptId}/complete", [
            'result' => 'cross-claim',
            'claim_token' => $firstToken,
        ], $this->headers())
            ->assertStatus(409)
            ->assertJsonPath('reason', 'claim_mismatch');

        $this->assertSame('running', ActivityAttempt::query()->findOrFail($secondAttemptId)->status->value);
        $this->assertSame('running', ActivityAttempt::query()->findOrFail($firstAttemptId)->status->value);
    }

    public function testAnotherCallerCannotClaimALeasedTaskToObtainAToken(): void
    {
        $workflow = WorkflowStub::make(TestGreetingWorkflow::class, 'claim-token-reclaim');
        $workflow->start('Taylor');
        $task = $this->stageFirstActivityTask($workflow);

        $this->postJson("/webhooks/activity-tasks/{$task->id}/claim", [
            'lease_owner' => 'worker-a',
        ], $this->headers())->assertOk();

        $this->postJson("/webhooks/activity-tasks/{$task->id}/claim", [
            'lease_owner' => 'worker-a',
        ], $this->headers())
            ->assertStatus(409)
            ->assertJsonPath('claimed', false)
            ->assertJsonPath('claim_token', null);
    }

    /**
     * @return array{0: WorkflowStub, 1: string, 2: string}
     */
    private function claimFirstActivity(string $instanceId): array
    {
        $workflow = WorkflowStub::make(TestGreetingWorkflow::class, $instanceId);
        $workflow->start('Taylor');
        $task = $this->stageFirstActivityTask($workflow);

        $claim = $this->postJson("/webhooks/activity-tasks/{$task->id}/claim", [
            'lease_owner' => 'remote-worker-1',
        ], $this->headers())
            ->assertOk()
            ->assertJsonPath('claimed', true);
        $this->assertTrue($claim->headers->hasCacheControlDirective('private'));
        $this->assertTrue($claim->headers->hasCacheControlDirective('no-store'));

        return [$workflow, (string) $claim->json('activity_attempt_id'), (string) $claim->json('claim_token')];
    }

    private function stageFirstActivityTask(WorkflowStub $workflow): WorkflowTask
    {
        /** @var WorkflowTask $workflowTask */
        $workflowTask = WorkflowTask::query()
            ->where('workflow_run_id', $workflow->runId())
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->orderBy('created_at')
            ->firstOrFail();

        $this->app->call([new RunWorkflowTask($workflowTask->id), 'handle']);

        /** @var WorkflowTask $activityTask */
        $activityTask = WorkflowTask::query()
            ->where('workflow_run_id', $workflow->runId())
            ->where('task_type', TaskType::Activity->value)
            ->where('status', TaskStatus::Ready->value)
            ->orderBy('created_at')
            ->firstOrFail();

        return $activityTask;
    }

    private function historyCount(WorkflowStub $workflow): int
    {
        return WorkflowHistoryEvent::query()->where('workflow_run_id', $workflow->runId())->count();
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return [
            'Authorization' => self::DEPLOYMENT_TOKEN,
        ];
    }
}
