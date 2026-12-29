<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Fixtures\V2\TestGreetingWorkflow;
use Tests\TestCase;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Support\EnforceWebhookRoutePolicy;
use Workflow\V2\Support\WebhookRoutePolicy;
use Workflow\V2\Support\WorkerProtocolVersion;
use Workflow\V2\Webhooks;
use Workflow\V2\WorkflowStub;

/**
 * The V2 webhook surface is authorized as a class: every registered route has
 * one reviewed policy row, every handler authenticates, the shared guard
 * refuses undeclared routes, settlement requires the claim's token, and an
 * unconfigured authentication method fails closed.
 */
final class V2WebhookRoutePolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'workflows.webhook_auth.method' => 'none',
            'workflows.v2.types.workflows' => [
                'test-greeting-workflow' => TestGreetingWorkflow::class,
            ],
        ]);

        Webhooks::routes([
            'greeting-alias' => TestGreetingWorkflow::class,
        ]);
    }

    public function testEveryRegisteredRouteHasExactlyOneReviewedPolicyAndTheGuard(): void
    {
        $seen = [];
        $count = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = $route->getName();

            if (! is_string($name) || ! str_starts_with($name, 'workflows.v2.')) {
                continue;
            }

            $count++;
            $row = WebhookRoutePolicy::rowFor($name);
            $this->assertNotNull($row, "Route {$name} has no WebhookRoutePolicy row.");
            $this->assertContains(EnforceWebhookRoutePolicy::class, $route->gatherMiddleware(), $name);
            $seen[$row] = true;
        }

        $this->assertSame(35, $count, 'The reviewed V2 webhook route count changed.');
        $this->assertSame(
            [],
            array_values(array_diff(array_keys(WebhookRoutePolicy::ROUTES), array_keys($seen))),
            'Inventory rows match no registered route.'
        );
    }

    public function testEveryRouteHandlerAuthenticatesBeforeItRuns(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/V2/Webhooks.php');
        $start = strpos($source, 'private static function registerRoutes(');
        $this->assertNotFalse($start);
        $end = strpos($source, "\n    }\n", $start);
        $body = substr($source, $start, $end - $start);

        $routes = preg_match_all('/Route::(?:get|post|put|patch|delete|any|match)\(/', $body);
        $this->assertSame(35, $routes);
        $this->assertSame($routes, substr_count($body, '$request = self::validateAuth($request);'));
        $this->assertStringNotContainsString('Route::group(', $body);
    }

    public function testAnUndeclaredWebhookRouteIsRefusedByTheGuard(): void
    {
        Route::middleware(EnforceWebhookRoutePolicy::class)
            ->get('webhooks/undeclared', static fn (): string => 'reached')
            ->name('workflows.v2.undeclared');

        $this->get('/webhooks/undeclared')
            ->assertForbidden();
    }

    public function testProofRowsMatchTheHandlersThatCheckAClaimToken(): void
    {
        $proven = array_keys(array_filter(
            WebhookRoutePolicy::ROUTES,
            static fn (string $proof): bool => $proof !== WebhookRoutePolicy::PROOF_NONE,
        ));
        sort($proven);

        $this->assertSame([
            'workflows.v2.activity-attempts.complete',
            'workflows.v2.activity-attempts.fail',
            'workflows.v2.activity-attempts.heartbeat',
            'workflows.v2.workflow-tasks.complete',
            'workflows.v2.workflow-tasks.fail',
            'workflows.v2.workflow-tasks.heartbeat',
        ], $proven);
    }

    public function testWorkflowTaskSettlementRequiresTheClaimToken(): void
    {
        config()->set('queue.default', 'redis');
        config()
            ->set('queue.connections.redis.driver', 'redis');
        Queue::fake();

        $workflow = WorkflowStub::make(TestGreetingWorkflow::class, 'wf-claim-token');
        $workflow->start('Taylor');

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()
            ->where('workflow_run_id', $workflow->runId())
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->firstOrFail();

        $claim = $this->postJson("/webhooks/workflow-tasks/{$task->id}/claim", [
            'lease_owner' => 'token-worker',
        ])->assertOk();
        $token = $claim->json('claim_token');
        $this->assertIsString($token);
        $this->assertNotSame('', $token);
        $this->assertStringContainsString('no-store', (string) $claim->headers->get('Cache-Control'));

        // The lease owner and task id are visible to others; they settle nothing.
        $this->postJson("/webhooks/workflow-tasks/{$task->id}/heartbeat", [
            'lease_owner' => 'token-worker',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('claim_token');

        foreach (['heartbeat', 'fail', 'complete'] as $action) {
            $this->withHeader('X-Durable-Workflow-Protocol-Version', WorkerProtocolVersion::VERSION)
                ->postJson("/webhooks/workflow-tasks/{$task->id}/{$action}", [
                    'lease_owner' => 'token-worker',
                    'claim_token' => 'forged-' . $token,
                    'failure' => [
                        'message' => 'forged',
                    ],
                    'commands' => [[
                        'type' => 'complete_workflow',
                        'result' => 'forged',
                    ]],
                ])
                ->assertStatus(409)
                ->assertJsonPath('reason', 'claim_token_mismatch');
        }

        // The token never appears in other projections of the task.
        $describe = $this->getJson('/webhooks/instances/wf-claim-token/describe');
        $this->assertStringNotContainsString($token, (string) $describe->getContent());

        $this->postJson("/webhooks/workflow-tasks/{$task->id}/heartbeat", [
            'lease_owner' => 'token-worker',
            'claim_token' => $token,
        ])->assertOk();

        // A token proves only the attempt it was issued for.
        $task->refresh();
        $task->forceFill([
            'attempt_count' => $task->attempt_count + 1,
        ])->save();
        $this->postJson("/webhooks/workflow-tasks/{$task->id}/heartbeat", [
            'lease_owner' => 'token-worker',
            'claim_token' => $token,
        ])->assertStatus(409)
            ->assertJsonPath('reason', 'claim_token_mismatch');
    }

    public function testAnUnleasedTaskCannotBeSettledOrRacedWithoutAClaim(): void
    {
        config()->set('queue.default', 'redis');
        config()
            ->set('queue.connections.redis.driver', 'redis');
        Queue::fake();

        $workflow = WorkflowStub::make(TestGreetingWorkflow::class, 'wf-unleased-settle');
        $workflow->start('Taylor');

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()
            ->where('workflow_run_id', $workflow->runId())
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->firstOrFail();

        // Embedded workers lease under the task id, so it is a guessable owner.
        foreach (['complete', 'fail', 'heartbeat'] as $action) {
            $this->withHeader('X-Durable-Workflow-Protocol-Version', WorkerProtocolVersion::VERSION)
                ->postJson("/webhooks/workflow-tasks/{$task->id}/{$action}", [
                    'lease_owner' => $task->id,
                    'failure' => [
                        'message' => 'forged',
                    ],
                    'commands' => [[
                        'type' => 'complete_workflow',
                        'result' => 'forged',
                    ]],
                ])
                ->assertStatus(409)
                ->assertJsonPath('reason', 'task_not_leased');
        }

        $this->assertSame(TaskStatus::Ready, $task->fresh()->status);
    }

    public function testALeasedTaskExecutesOnlyForItsClaim(): void
    {
        config()->set('queue.default', 'redis');
        config()
            ->set('queue.connections.redis.driver', 'redis');
        Queue::fake();

        $workflow = WorkflowStub::make(TestGreetingWorkflow::class, 'wf-leased-execute');
        $workflow->start('Taylor');

        /** @var WorkflowTask $task */
        $task = WorkflowTask::query()
            ->where('workflow_run_id', $workflow->runId())
            ->where('task_type', TaskType::Workflow->value)
            ->where('status', TaskStatus::Ready->value)
            ->firstOrFail();

        $this->postJson("/webhooks/workflow-tasks/{$task->id}/claim", [
            'lease_owner' => 'remote-worker',
        ])->assertOk();

        $this->postJson("/webhooks/workflow-tasks/{$task->id}/execute", [
            'claim_token' => 'forged',
        ])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'claim_token_mismatch');
        $this->assertSame(TaskStatus::Leased, $task->fresh()->status);
    }

    public function testRoutesRegisteredInsideANamedGroupKeepTheirPolicy(): void
    {
        $this->assertSame(
            WebhookRoutePolicy::PROOF_WORKFLOW_TASK_CLAIM,
            WebhookRoutePolicy::proofFor('api.workflows.v2.workflow-tasks.complete')
        );
        $this->assertSame('workflows.v2.start.*', WebhookRoutePolicy::rowFor('api.workflows.v2.start.greeting-alias'));
        $this->assertNull(WebhookRoutePolicy::rowFor('workflows.v2.unreviewed'));
    }

    public function testWebhooksFailClosedWithoutAConfiguredAuthMethod(): void
    {
        foreach ([null, '', '  '] as $unset) {
            config([
                'workflows.webhook_auth.method' => $unset,
            ]);
            $this->getJson('/webhooks/instances/missing/describe')
                ->assertStatus(503);
            $this->postJson('/webhooks/start/greeting-alias', [
                'workflow_id' => 'unauthenticated',
            ])->assertStatus(503);
        }

        config([
            'workflows.webhook_auth.method' => 'none',
        ]);
        $this->getJson('/webhooks/instances/missing/describe')
            ->assertNotFound();
    }

    public function testThePackageConfigurationShipsNoDefaultAuthMethod(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/src/config/workflows.php');

        $this->assertStringContainsString(
            "'method' => Env::dw('DW_WEBHOOKS_AUTH_METHOD', 'WORKFLOW_WEBHOOKS_AUTH_METHOD', null),",
            $source,
        );
    }
}
