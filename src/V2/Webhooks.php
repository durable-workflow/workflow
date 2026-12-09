<?php

declare(strict_types=1);

namespace Workflow\V2;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use LogicException;
use ReflectionNamedType;
use ReflectionParameter;
use Workflow\Auth\NullAuthenticator;
use Workflow\Auth\SignatureAuthenticator;
use Workflow\Auth\TokenAuthenticator;
use Workflow\Auth\WebhookAuthenticator;
use Workflow\Auth\WebhookAuthMethod;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\V2\Contracts\ActivityTaskBridge as ActivityTaskBridgeContract;
use Workflow\V2\Contracts\ClaimBoundActivityTaskBridge;
use Workflow\V2\Contracts\ClaimBoundWorkflowTaskBridge;
use Workflow\V2\Contracts\LeaseAwareWorkflowTaskBridge;
use Workflow\V2\Contracts\ProtocolAwareWorkflowTaskBridge;
use Workflow\V2\Contracts\WorkflowControlPlane;
use Workflow\V2\Contracts\WorkflowTaskBridge as WorkflowTaskBridgeContract;
use Workflow\V2\Enums\CommandOutcome;
use Workflow\V2\Enums\DuplicateStartPolicy;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Exceptions\InvalidCommandRequestIdException;
use Workflow\V2\Exceptions\UpdateValidationFailedException;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Support\ActivityAttemptClaimToken;
use Workflow\V2\Support\CommandResponse;
use Workflow\V2\Support\ConditionWaitResolutionClock;
use Workflow\V2\Support\ConfiguredV2Models;
use Workflow\V2\Support\DefaultWorkflowTaskBridge;
use Workflow\V2\Support\EnforceWebhookRoutePolicy;
use Workflow\V2\Support\EntryMethod;
use Workflow\V2\Support\HeartbeatProgress;
use Workflow\V2\Support\NamespaceScope;
use Workflow\V2\Support\QueryResponse;
use Workflow\V2\Support\TaskFairnessKey;
use Workflow\V2\Support\TaskFairnessScheduler;
use Workflow\V2\Support\TaskFairnessState;
use Workflow\V2\Support\TaskPriority;
use Workflow\V2\Support\TypeRegistry;
use Workflow\V2\Support\UpdateWaitPolicy;
use Workflow\V2\Support\WorkerProtocolVersion;
use Workflow\V2\Support\WorkflowInstanceId;
use Workflow\V2\Support\WorkflowTaskClaimToken;

final class Webhooks
{
    private const FAIRNESS_BUCKET_WORKFLOW_TASK = 'workflow_task';

    private const FAIRNESS_BUCKET_ACTIVITY_TASK = 'activity_task';

    /**
     * @param array<int|string, class-string<Workflow>> $workflows
     */
    public static function routes(array $workflows, ?string $basePath = null): void
    {
        $basePath = rtrim($basePath ?? config('workflows.webhooks_route', 'webhooks'), '/');
        $workflows = self::normalizeWorkflows($workflows);
        $controlPlaneStartTypes = self::controlPlaneStartTypes($workflows);

        // Every webhook route passes the shared policy guard, which refuses a
        // route without a reviewed WebhookRoutePolicy row.
        Route::middleware(EnforceWebhookRoutePolicy::class)->group(
            static fn () => self::registerRoutes($workflows, $basePath, $controlPlaneStartTypes),
        );
    }

    /**
     * @param array<string, class-string<Workflow>> $workflows
     * @param array<string, string> $controlPlaneStartTypes
     */
    private static function registerRoutes(array $workflows, string $basePath, array $controlPlaneStartTypes): void
    {
        foreach ($workflows as $alias => $workflow) {
            Route::post("{$basePath}/start/{$alias}", static function (Request $request) use ($alias, $workflow) {
                $request = self::validateAuth($request);
                $commandContext = self::commandContext($request);

                [$instanceId, $arguments, $startOptions] = self::resolveStartArguments($workflow, $request->all());
                self::guardStartInScope($instanceId);

                $stub = WorkflowStub::make($workflow, $instanceId)->withCommandContext($commandContext);
                try {
                    $result = $stub->attemptStart(...[...$arguments, $startOptions]);
                } catch (PayloadProtectionException $exception) {
                    return self::payloadProtectionRefusal($exception);
                }

                return self::commandResponse($result, match ($result->outcome()) {
                    CommandOutcome::ReturnedExistingActive->value => 200,
                    CommandOutcome::StartedNew->value => 202,
                    default => 409,
                }, TypeRegistry::for($workflow));
            })->name("workflows.v2.start.{$alias}");

            Route::post("{$basePath}/start/{$alias}/signals/{signal}", static function (
                Request $request,
                string $signal,
            ) use ($alias, $workflow) {
                $request = self::validateAuth($request);
                $commandContext = self::commandContext($request);
                $signalArguments = self::resolveArgumentsField($request->all(), 'signal_arguments');
                [$instanceId, $arguments, $startOptions] = self::resolveStartArguments(
                    $workflow,
                    $request->all(),
                    DuplicateStartPolicy::ReturnExistingActive,
                );
                self::guardStartInScope($instanceId);

                if ($startOptions->duplicateStartPolicy !== DuplicateStartPolicy::ReturnExistingActive) {
                    throw ValidationException::withMessages([
                        'on_duplicate' => [
                            'The on_duplicate field must be return_existing_active for signal-with-start.',
                        ],
                    ]);
                }

                $stub = WorkflowStub::make($workflow, $instanceId)->withCommandContext($commandContext);
                try {
                    $result = $stub->attemptSignalWithStart(
                        $signal,
                        $signalArguments,
                        ...[...$arguments, $startOptions],
                    );
                } catch (InvalidCommandRequestIdException $exception) {
                    return self::reservedRequestIdResponse($exception);
                } catch (PayloadProtectionException $exception) {
                    return self::payloadProtectionRefusal($exception);
                }

                return self::commandResponse($result, match ($result->outcome()) {
                    CommandOutcome::RejectedUnknownSignal->value => 404,
                    CommandOutcome::RejectedInvalidArguments->value => 422,
                    default => $result->accepted() ? 202 : 409,
                }, TypeRegistry::for($workflow));
            })->name("workflows.v2.start-signal.{$alias}");
        }

        Route::get("{$basePath}/activity-tasks/poll", static function (Request $request) {
            $request = self::validateAuth($request);

            return self::activityTaskPollResponse(
                self::resolvePollConnection($request->all()),
                self::resolvePollQueue($request->all()),
                self::resolvePollLimit($request->all()),
                self::resolvePollCompatibility($request->all()),
            );
        })->name('workflows.v2.activity-tasks.poll');

        Route::post("{$basePath}/activity-tasks/{taskId}/claim", static function (
            Request $request,
            string $taskId,
        ) {
            $request = self::validateAuth($request);

            return self::activityTaskClaimResponse($taskId, self::resolveActivityLeaseOwner($request->all()));
        })->name('workflows.v2.activity-tasks.claim');

        Route::get("{$basePath}/activity-attempts/{attemptId}", static function (
            Request $request,
            string $attemptId,
        ) {
            $request = self::validateAuth($request);
            self::guardActivityAttemptInScope($attemptId);

            return self::activityAttemptStatusResponse(ActivityTaskBridge::status($attemptId));
        })->name('workflows.v2.activity-attempts.status');

        Route::post("{$basePath}/activity-attempts/{attemptId}/heartbeat", static function (
            Request $request,
            string $attemptId,
        ) {
            $request = self::validateAuth($request);
            self::guardActivityAttemptInScope($attemptId);
            $progress = self::resolveActivityHeartbeatProgress($request->all());
            $claimToken = self::resolveRequiredActivityClaimToken($request->all());

            $bridge = self::claimBoundActivityTaskBridge();
            if ($bridge === null) {
                return self::activityClaimBoundUnavailable($attemptId, 'claim_bound_heartbeat_unavailable');
            }

            return self::activityAttemptStatusResponse($bridge->heartbeatForClaim($attemptId, $claimToken, $progress));
        })->name('workflows.v2.activity-attempts.heartbeat');

        Route::post("{$basePath}/activity-attempts/{attemptId}/complete", static function (
            Request $request,
            string $attemptId,
        ) {
            $request = self::validateAuth($request);
            self::guardActivityAttemptInScope($attemptId);
            $result = self::resolveActivityResult($request->all());
            $claimToken = self::resolveRequiredActivityClaimToken($request->all());

            $bridge = self::claimBoundActivityTaskBridge();
            if ($bridge === null) {
                return self::activityClaimBoundUnavailable($attemptId, 'claim_bound_completion_unavailable');
            }

            return self::activityAttemptOutcomeResponse($bridge->completeForClaim($attemptId, $claimToken, $result));
        })->name('workflows.v2.activity-attempts.complete');

        Route::post("{$basePath}/activity-attempts/{attemptId}/fail", static function (
            Request $request,
            string $attemptId,
        ) {
            $request = self::validateAuth($request);
            self::guardActivityAttemptInScope($attemptId);
            $failure = self::resolveActivityFailure($request->all());
            $claimToken = self::resolveRequiredActivityClaimToken($request->all());

            $bridge = self::claimBoundActivityTaskBridge();
            if ($bridge === null) {
                return self::activityClaimBoundUnavailable($attemptId, 'claim_bound_failure_unavailable');
            }

            return self::activityAttemptOutcomeResponse($bridge->failForClaim($attemptId, $claimToken, $failure));
        })->name('workflows.v2.activity-attempts.fail');

        Route::get("{$basePath}/workflow-tasks/poll", static function (Request $request) {
            $request = self::validateAuth($request);

            return self::workflowTaskPollResponse(
                self::resolvePollConnection($request->all()),
                self::resolvePollQueue($request->all()),
                self::resolvePollLimit($request->all()),
                self::resolvePollCompatibility($request->all()),
            );
        })->name('workflows.v2.workflow-tasks.poll');

        Route::post("{$basePath}/workflow-tasks/{taskId}/claim", static function (
            Request $request,
            string $taskId,
        ) {
            $request = self::validateAuth($request);

            return self::workflowTaskClaimResponse($taskId, self::resolveWorkflowLeaseOwner($request->all()));
        })->name('workflows.v2.workflow-tasks.claim');

        Route::get("{$basePath}/workflow-tasks/{taskId}/history", static function (
            Request $request,
            string $taskId,
        ) {
            $request = self::validateAuth($request);

            return self::workflowTaskHistoryResponse($taskId);
        })->name('workflows.v2.workflow-tasks.history');

        Route::post("{$basePath}/workflow-tasks/{taskId}/execute", static function (
            Request $request,
            string $taskId,
        ) {
            $request = self::validateAuth($request);
            self::guardTaskInScope($taskId);

            return self::workflowTaskExecuteRefusal($taskId, $request->all())
                ?? self::workflowTaskExecuteResponse($taskId);
        })->name('workflows.v2.workflow-tasks.execute');

        Route::post("{$basePath}/workflow-tasks/{taskId}/complete", static function (
            Request $request,
            string $taskId,
        ) {
            $request = self::validateAuth($request);
            self::guardTaskInScope($taskId);

            return self::workflowTaskCompleteResponse($taskId, $request);
        })->name('workflows.v2.workflow-tasks.complete');

        Route::post("{$basePath}/workflow-tasks/{taskId}/fail", static function (
            Request $request,
            string $taskId,
        ) {
            $request = self::validateAuth($request);
            self::guardTaskInScope($taskId);

            $failure = self::resolveWorkflowTaskFailure($request->all());
            $leaseOwner = self::resolveRequiredWorkflowLeaseOwner($request->all());

            return self::workflowTaskClaimRefusal($taskId, $request->all())
                ?? self::workflowTaskFailResponse($taskId, $failure, $leaseOwner);
        })->name('workflows.v2.workflow-tasks.fail');

        Route::post("{$basePath}/workflow-tasks/{taskId}/heartbeat", static function (
            Request $request,
            string $taskId,
        ) {
            $request = self::validateAuth($request);
            self::guardTaskInScope($taskId);

            $leaseOwner = self::resolveRequiredWorkflowLeaseOwner($request->all());

            return self::workflowTaskClaimRefusal($taskId, $request->all())
                ?? self::workflowTaskHeartbeatResponse($taskId, $leaseOwner);
        })->name('workflows.v2.workflow-tasks.heartbeat');

        Route::post("{$basePath}/instances/{workflowId}/runs/{runId}/queries/{query}", static function (
            Request $request,
            string $workflowId,
            string $runId,
            string $query,
        ) {
            $request = self::validateAuth($request);

            $response = QueryResponse::execute(
                self::selectionStub($workflowId, $runId),
                $query,
                self::resolveQueryArguments($request->all()),
                'run',
            );

            return response()->json($response['payload'], $response['status']);
        })->name('workflows.v2.runs.query');

        Route::post("{$basePath}/instances/{workflowId}/queries/{query}", static function (
            Request $request,
            string $workflowId,
            string $query,
        ) {
            $request = self::validateAuth($request);

            $response = QueryResponse::execute(
                self::selectionStub($workflowId),
                $query,
                self::resolveQueryArguments($request->all()),
                'instance',
            );

            return response()->json($response['payload'], $response['status']);
        })->name('workflows.v2.query');

        Route::post("{$basePath}/instances/{workflowId}/runs/{runId}/signals/{signal}", static function (
            Request $request,
            string $workflowId,
            string $runId,
            string $signal,
        ) {
            $request = self::validateAuth($request);

            try {
                $result = self::selectionStub($workflowId, $runId)
                    ->withCommandContext(self::commandContext($request))
                    ->attemptSignalWithArguments($signal, self::resolveSignalArguments($request->all()));
            } catch (InvalidCommandRequestIdException $exception) {
                return self::reservedRequestIdResponse($exception);
            } catch (PayloadProtectionException $exception) {
                return self::payloadProtectionRefusal($exception);
            }

            return self::commandResponse($result, match ($result->outcome()) {
                CommandOutcome::RejectedUnknownSignal->value => 404,
                CommandOutcome::RejectedInvalidArguments->value => 422,
                default => $result->accepted() ? 202 : 409,
            });
        })->name('workflows.v2.runs.signal');

        Route::post("{$basePath}/instances/{workflowId}/signals/{signal}", static function (
            Request $request,
            string $workflowId,
            string $signal,
        ) {
            $request = self::validateAuth($request);

            try {
                $result = self::selectionStub($workflowId)
                    ->withCommandContext(self::commandContext($request))
                    ->attemptSignalWithArguments($signal, self::resolveSignalArguments($request->all()));
            } catch (InvalidCommandRequestIdException $exception) {
                return self::reservedRequestIdResponse($exception);
            } catch (PayloadProtectionException $exception) {
                return self::payloadProtectionRefusal($exception);
            }

            return self::commandResponse($result, match ($result->outcome()) {
                CommandOutcome::RejectedUnknownSignal->value => 404,
                CommandOutcome::RejectedInvalidArguments->value => 422,
                default => $result->accepted() ? 202 : 409,
            });
        })->name('workflows.v2.signal');

        Route::post("{$basePath}/instances/{workflowId}/runs/{runId}/updates/{update}", static function (
            Request $request,
            string $workflowId,
            string $runId,
            string $update,
        ) {
            $request = self::validateAuth($request);

            $stub = self::selectionStub($workflowId, $runId)
                ->withCommandContext(self::commandContext($request));
            $submitAcceptedOnly = self::shouldSubmitUpdate($request->all());
            $stub = $submitAcceptedOnly
                ? $stub
                : $stub->withUpdateWaitTimeout(self::resolveUpdateWaitTimeout($request->all()));
            try {
                $result = self::issueUpdate($stub, $update, $request, $submitAcceptedOnly);
            } catch (UpdateValidationFailedException $exception) {
                return self::updateValidationFailedResponse($exception);
            } catch (PayloadProtectionException $exception) {
                return self::payloadProtectionRefusal($exception);
            }

            return self::commandResponse($result, match (true) {
                $result->outcome() === CommandOutcome::RejectedUnknownUpdate
->value => 404,
                $result->outcome() === CommandOutcome::RejectedInvalidArguments
->value => 422,
                $result->rejected() => 409,
                $result instanceof UpdateResult && $result->failed() => 422,
                $result instanceof UpdateResult && $result->updateStatus() === 'accepted' => 202,
                default => 200,
            });
        })->name('workflows.v2.runs.update');

        Route::post("{$basePath}/instances/{workflowId}/updates/{update}", static function (
            Request $request,
            string $workflowId,
            string $update,
        ) {
            $request = self::validateAuth($request);

            $stub = self::selectionStub($workflowId)
                ->withCommandContext(self::commandContext($request));
            $submitAcceptedOnly = self::shouldSubmitUpdate($request->all());
            $stub = $submitAcceptedOnly
                ? $stub
                : $stub->withUpdateWaitTimeout(self::resolveUpdateWaitTimeout($request->all()));
            try {
                $result = self::issueUpdate($stub, $update, $request, $submitAcceptedOnly);
            } catch (UpdateValidationFailedException $exception) {
                return self::updateValidationFailedResponse($exception);
            } catch (PayloadProtectionException $exception) {
                return self::payloadProtectionRefusal($exception);
            }

            return self::commandResponse($result, match (true) {
                $result->outcome() === CommandOutcome::RejectedUnknownUpdate
->value => 404,
                $result->outcome() === CommandOutcome::RejectedInvalidArguments
->value => 422,
                $result->rejected() => 409,
                $result instanceof UpdateResult && $result->failed() => 422,
                $result instanceof UpdateResult && $result->updateStatus() === 'accepted' => 202,
                default => 200,
            });
        })->name('workflows.v2.update');

        Route::get("{$basePath}/instances/{workflowId}/runs/{runId}/updates/{updateId}", static function (
            Request $request,
            string $workflowId,
            string $runId,
            string $updateId,
        ) {
            $request = self::validateAuth($request);

            try {
                $result = self::selectionStub($workflowId, $runId)->inspectUpdate($updateId, supportsProtection: false);
            } catch (LogicException $exception) {
                return response()->json([
                    'message' => $exception->getMessage(),
                ], 404);
            }

            return self::updateLookupResponse($result);
        })->name('workflows.v2.runs.update-status');

        Route::get("{$basePath}/instances/{workflowId}/updates/{updateId}", static function (
            Request $request,
            string $workflowId,
            string $updateId,
        ) {
            $request = self::validateAuth($request);

            try {
                $result = self::selectionStub($workflowId)->inspectUpdate($updateId, supportsProtection: false);
            } catch (LogicException $exception) {
                return response()->json([
                    'message' => $exception->getMessage(),
                ], 404);
            }

            return self::updateLookupResponse($result);
        })->name('workflows.v2.update-status');

        Route::post(
            "{$basePath}/instances/{workflowId}/runs/{runId}/repair",
            static function (Request $request, string $workflowId, string $runId) {
                $request = self::validateAuth($request);

                $result = self::selectionStub($workflowId, $runId)
                    ->withCommandContext(self::commandContext($request))
                    ->attemptRepair();

                return self::commandResponse($result, $result->accepted() ? 200 : 409);
            }
        )->name('workflows.v2.runs.repair');

        Route::post(
            "{$basePath}/instances/{workflowId}/repair",
            static function (Request $request, string $workflowId) {
                $request = self::validateAuth($request);

                $result = self::selectionStub($workflowId)
                    ->withCommandContext(self::commandContext($request))
                    ->attemptRepair();

                return self::commandResponse($result, $result->accepted() ? 200 : 409);
            }
        )->name('workflows.v2.repair');

        Route::post(
            "{$basePath}/instances/{workflowId}/runs/{runId}/cancel",
            static function (Request $request, string $workflowId, string $runId) {
                $request = self::validateAuth($request);

                $reason = is_string($request->input('reason')) ? $request->input('reason') : null;

                $result = self::selectionStub($workflowId, $runId)
                    ->withCommandContext(self::commandContext($request))
                    ->attemptCancel($reason);

                return self::commandResponse($result, $result->accepted() ? 200 : 409);
            }
        )->name('workflows.v2.runs.cancel');

        Route::post(
            "{$basePath}/instances/{workflowId}/cancel",
            static function (Request $request, string $workflowId) {
                $request = self::validateAuth($request);

                $reason = is_string($request->input('reason')) ? $request->input('reason') : null;

                $result = self::selectionStub($workflowId)
                    ->withCommandContext(self::commandContext($request))
                    ->attemptCancel($reason);

                return self::commandResponse($result, $result->accepted() ? 200 : 409);
            }
        )->name('workflows.v2.cancel');

        Route::post(
            "{$basePath}/instances/{workflowId}/runs/{runId}/terminate",
            static function (Request $request, string $workflowId, string $runId) {
                $request = self::validateAuth($request);

                $reason = is_string($request->input('reason')) ? $request->input('reason') : null;

                $result = self::selectionStub($workflowId, $runId)
                    ->withCommandContext(self::commandContext($request))
                    ->attemptTerminate($reason);

                return self::commandResponse($result, $result->accepted() ? 200 : 409);
            }
        )->name('workflows.v2.runs.terminate');

        Route::post(
            "{$basePath}/instances/{workflowId}/terminate",
            static function (Request $request, string $workflowId) {
                $request = self::validateAuth($request);

                $reason = is_string($request->input('reason')) ? $request->input('reason') : null;

                $result = self::selectionStub($workflowId)
                    ->withCommandContext(self::commandContext($request))
                    ->attemptTerminate($reason);

                return self::commandResponse($result, $result->accepted() ? 200 : 409);
            }
        )->name('workflows.v2.terminate');

        Route::post(
            "{$basePath}/instances/{workflowId}/runs/{runId}/archive",
            static function (Request $request, string $workflowId, string $runId) {
                $request = self::validateAuth($request);

                $reason = is_string($request->input('reason')) ? $request->input('reason') : null;

                $result = self::selectionStub($workflowId, $runId)
                    ->withCommandContext(self::commandContext($request))
                    ->attemptArchive($reason);

                return self::commandResponse($result, $result->accepted() ? 200 : 409);
            }
        )->name('workflows.v2.runs.archive');

        Route::post(
            "{$basePath}/instances/{workflowId}/archive",
            static function (Request $request, string $workflowId) {
                $request = self::validateAuth($request);

                $reason = is_string($request->input('reason')) ? $request->input('reason') : null;

                $result = self::selectionStub($workflowId)
                    ->withCommandContext(self::commandContext($request))
                    ->attemptArchive($reason);

                return self::commandResponse($result, $result->accepted() ? 200 : 409);
            }
        )->name('workflows.v2.archive');

        Route::post("{$basePath}/control-plane/start", static function (Request $request) use (
            $controlPlaneStartTypes
        ) {
            $request = self::validateAuth($request);

            return self::controlPlaneStartResponse($request->all(), $controlPlaneStartTypes);
        })->name('workflows.v2.control-plane.start');

        Route::get("{$basePath}/instances/{workflowId}/describe", static function (
            Request $request,
            string $workflowId,
        ) {
            $request = self::validateAuth($request);

            return self::describeResponse($workflowId);
        })->name('workflows.v2.describe');

        Route::get("{$basePath}/instances/{workflowId}/runs/{runId}/describe", static function (
            Request $request,
            string $workflowId,
            string $runId,
        ) {
            $request = self::validateAuth($request);

            return self::describeResponse($workflowId, $runId);
        })->name('workflows.v2.runs.describe');

        Route::get("{$basePath}/task-queues/{queue}/priority-fairness", static function (
            Request $request,
            string $queue,
        ) {
            $request = self::validateAuth($request);

            return self::taskQueuePriorityFairnessResponse($queue);
        })->name('workflows.v2.task-queues.priority-fairness');
    }

    /**
     * @param array<int|string, class-string<Workflow>> $workflows
     * @return array<string, class-string<Workflow>>
     */
    private static function normalizeWorkflows(array $workflows): array
    {
        $normalized = [];

        foreach ($workflows as $alias => $workflow) {
            if (! is_string($workflow) || ! is_subclass_of($workflow, Workflow::class)) {
                throw new LogicException(sprintf(
                    'Webhook workflow [%s] must extend %s.',
                    (string) $workflow,
                    Workflow::class
                ));
            }

            $resolvedAlias = is_int($alias)
                ? self::inferredAlias($workflow)
                : $alias;

            if (preg_match('/^[A-Za-z0-9._-]+$/', $resolvedAlias) !== 1) {
                throw new LogicException(sprintf(
                    'Webhook alias [%s] for workflow [%s] contains unsupported characters.',
                    $resolvedAlias,
                    $workflow,
                ));
            }

            $normalized[$resolvedAlias] = $workflow;
        }

        return $normalized;
    }

    /**
     * Identities the generic HTTP start route may resolve from this explicit
     * webhook registration. Every accepted identity is translated to the
     * declared workflow's canonical durable type before adapter dispatch.
     *
     * @param array<string, class-string<Workflow>> $workflows
     * @return array<string, string>
     */
    private static function controlPlaneStartTypes(array $workflows): array
    {
        $identities = [];

        foreach ($workflows as $alias => $workflow) {
            $workflowType = TypeRegistry::for($workflow);

            foreach (array_unique([$alias, $workflowType, $workflow]) as $identity) {
                if (isset($identities[$identity]) && $identities[$identity] !== $workflowType) {
                    throw new LogicException(sprintf(
                        'Webhook workflow identity [%s] resolves to more than one durable workflow type.',
                        $identity,
                    ));
                }

                $identities[$identity] = $workflowType;
            }
        }

        return $identities;
    }

    /**
     * @param class-string<Workflow> $workflow
     * @return array{0: ?string, 1: array<int, mixed>, 2: StartOptions}
     */
    private static function resolveStartArguments(
        string $workflow,
        array $payload,
        DuplicateStartPolicy $defaultDuplicateStartPolicy = DuplicateStartPolicy::RejectDuplicate,
    ): array {
        $hasInstanceId = array_key_exists('workflow_id', $payload);
        $instanceId = $payload['workflow_id'] ?? null;
        $onDuplicate = $payload['on_duplicate'] ?? $defaultDuplicateStartPolicy->value;
        $visibility = $payload['visibility'] ?? [];

        if ($hasInstanceId && ! is_string($instanceId)) {
            throw ValidationException::withMessages([
                'workflow_id' => [WorkflowInstanceId::validationMessage('workflow_id')],
            ]);
        }

        if (is_string($instanceId)) {
            try {
                WorkflowInstanceId::assertValid($instanceId);
            } catch (LogicException) {
                throw ValidationException::withMessages([
                    'workflow_id' => [WorkflowInstanceId::validationMessage('workflow_id')],
                ]);
            }
        }

        if (! is_string($onDuplicate)) {
            throw ValidationException::withMessages([
                'on_duplicate' => ['The on_duplicate field must be a string.'],
            ]);
        }

        try {
            $duplicateStartPolicy = DuplicateStartPolicy::from($onDuplicate);
        } catch (\ValueError) {
            throw ValidationException::withMessages([
                'on_duplicate' => ['The selected on_duplicate value is invalid.'],
            ]);
        }

        if (! is_array($visibility)) {
            throw ValidationException::withMessages([
                'visibility' => ['The visibility field must be an object.'],
            ]);
        }

        $businessKey = $visibility['business_key'] ?? null;
        $labels = $visibility['labels'] ?? [];
        $memo = $visibility['memo'] ?? [];

        if ($businessKey !== null && ! is_string($businessKey)) {
            throw ValidationException::withMessages([
                'visibility.business_key' => ['The visibility.business_key field must be a string.'],
            ]);
        }

        if (! is_array($labels)) {
            throw ValidationException::withMessages([
                'visibility.labels' => ['The visibility.labels field must be an object.'],
            ]);
        }

        if (! is_array($memo)) {
            throw ValidationException::withMessages([
                'visibility.memo' => ['The visibility.memo field must be an object.'],
            ]);
        }

        try {
            $startOptions = new StartOptions($duplicateStartPolicy, $businessKey, $labels, $memo);
        } catch (LogicException $exception) {
            throw ValidationException::withMessages([
                'visibility' => [$exception->getMessage()],
            ]);
        }

        unset($payload['workflow_id'], $payload['on_duplicate'], $payload['visibility']);

        $arguments = [];
        $missing = [];

        try {
            $method = EntryMethod::forWorkflow($workflow);
        } catch (LogicException $exception) {
            throw ValidationException::withMessages([
                'workflow' => [$exception->getMessage()],
            ]);
        }

        foreach ($method->getParameters() as $parameter) {
            if (self::isContainerInjected($parameter)) {
                continue;
            }

            $name = $parameter->getName();

            if (array_key_exists($name, $payload)) {
                $arguments[] = $payload[$name];

                continue;
            }

            if ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();

                continue;
            }

            $missing[$name] = ["The {$name} field is required."];
        }

        if ($missing !== []) {
            throw ValidationException::withMessages($missing);
        }

        return [$instanceId, $arguments, $startOptions];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int|string, mixed>
     */
    private static function resolveSignalArguments(array $payload): array
    {
        return self::resolveArgumentsField($payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int|string, mixed>
     */
    private static function resolveQueryArguments(array $payload): array
    {
        return self::resolveArgumentsField($payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int|string, mixed>
     */
    private static function resolveUpdateArguments(array $payload): array
    {
        return self::resolveArgumentsField($payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<int|string, mixed>
     */
    private static function resolveArgumentsField(array $payload, string $field = 'arguments'): array
    {
        if (! array_key_exists($field, $payload)) {
            return [];
        }

        $arguments = $payload[$field];

        if (! is_array($arguments)) {
            throw ValidationException::withMessages([
                $field => [sprintf('The %s field must be an array.', $field)],
            ]);
        }

        return array_is_list($arguments)
            ? array_values($arguments)
            : $arguments;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function shouldSubmitUpdate(array $payload): bool
    {
        return UpdateWaitPolicy::shouldSubmitAcceptedOnly($payload['wait_for'] ?? null);
    }

    private static function resolveUpdateWaitTimeout(array $payload): ?int
    {
        return UpdateWaitPolicy::requestedTimeoutSeconds($payload['wait_timeout_seconds'] ?? null);
    }

    private static function resolveActivityLeaseOwner(array $payload): ?string
    {
        if (! array_key_exists('lease_owner', $payload)) {
            return null;
        }

        $leaseOwner = $payload['lease_owner'];

        if (! is_string($leaseOwner)) {
            throw ValidationException::withMessages([
                'lease_owner' => ['The lease_owner field must be a non-empty string up to 255 characters.'],
            ]);
        }

        $leaseOwner = trim($leaseOwner);

        if ($leaseOwner === '' || mb_strlen($leaseOwner) > 255) {
            throw ValidationException::withMessages([
                'lease_owner' => ['The lease_owner field must be a non-empty string up to 255 characters.'],
            ]);
        }

        return $leaseOwner;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function resolveActivityHeartbeatProgress(array $payload): array
    {
        if (! array_key_exists('progress', $payload)) {
            return [];
        }

        $progress = $payload['progress'];

        if (! is_array($progress) || ($progress !== [] && array_is_list($progress))) {
            throw ValidationException::withMessages([
                'progress' => ['The progress field must be an object.'],
            ]);
        }

        try {
            HeartbeatProgress::normalizeForWrite($progress);
        } catch (LogicException $exception) {
            throw ValidationException::withMessages([
                'progress' => [$exception->getMessage()],
            ]);
        }

        return $progress;
    }

    private static function resolveActivityResult(array $payload): mixed
    {
        return $payload['result'] ?? null;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|string
     */
    private static function resolveActivityFailure(array $payload): array|string
    {
        if (! array_key_exists('failure', $payload)) {
            throw ValidationException::withMessages([
                'failure' => ['The failure field is required and must be a string or object.'],
            ]);
        }

        $failure = $payload['failure'];

        if (is_string($failure)) {
            return $failure;
        }

        if (! is_array($failure) || ($failure !== [] && array_is_list($failure))) {
            throw ValidationException::withMessages([
                'failure' => ['The failure field must be a string or object.'],
            ]);
        }

        return $failure;
    }

    /**
     * @param class-string<Workflow> $workflow
     */
    private static function inferredAlias(string $workflow): string
    {
        $type = TypeRegistry::for($workflow);

        if ($type === $workflow) {
            throw new LogicException(sprintf(
                'Workflow [%s] must define a #[Type(...)] attribute or be registered with an explicit webhook alias.',
                $workflow,
            ));
        }

        return $type;
    }

    private static function isContainerInjected(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType
            && ! $type->isBuiltin();
    }

    private static function validateAuth(Request $request): Request
    {
        $authenticatorClass = match (WebhookAuthMethod::configured()) {
            'none' => NullAuthenticator::class,
            'signature' => SignatureAuthenticator::class,
            'token' => TokenAuthenticator::class,
            'custom' => config('workflows.webhook_auth.custom.class'),
            default => null,
        };

        if (! is_subclass_of($authenticatorClass, WebhookAuthenticator::class)) {
            abort(401, 'Unauthorized');
        }

        return (new $authenticatorClass())->validate($request);
    }

    private static function commandContext(Request $request): CommandContext
    {
        return CommandContext::webhook($request, WebhookAuthMethod::configured());
    }

    private static function selectionStub(string $workflowId, ?string $runId = null): WorkflowStub
    {
        $namespace = self::instanceNamespaceInScope($workflowId);

        return $runId === null
            ? WorkflowStub::load($workflowId, $namespace)
            : WorkflowStub::loadSelection($workflowId, $runId, $namespace);
    }

    private static function issueUpdate(
        WorkflowStub $stub,
        string $update,
        Request $request,
        bool $submitAcceptedOnly,
    ): UpdateResult {
        $arguments = self::resolveUpdateArguments($request->all());

        return $submitAcceptedOnly
            ? $stub->submitUpdateWithArguments($update, $arguments, supportsProtection: false)
            : $stub->attemptUpdateWithArguments($update, $arguments, supportsProtection: false);
    }

    private static function payloadProtectionRefusal(PayloadProtectionException $exception)
    {
        return response()->json([
            'reason' => $exception->getMessage(),
        ], 409);
    }

    /**
     * A signal keyed under the runtime's reserved `workflow-signal:` prefix is
     * refused with 422 before anything is read or written. Other invalid keys
     * keep their existing behavior.
     */
    /**
     * The update validator could not be evaluated; nothing was recorded, so the
     * caller may retry (the Server answers the same case with
     * `update_validation_failed`).
     */
    private static function updateValidationFailedResponse(UpdateValidationFailedException $exception)
    {
        return response()->json([
            'workflow_id' => $exception->workflowInstanceId(),
            'run_id' => $exception->workflowRunId(),
            'update_name' => $exception->updateName(),
            'outcome' => 'update_validation_failed',
            'reason' => 'update_validation_failed',
            'message' => $exception->getMessage(),
            'retryable' => true,
        ], 503);
    }

    private static function reservedRequestIdResponse(InvalidCommandRequestIdException $exception)
    {
        if ($exception->reason() !== InvalidCommandRequestIdException::REASON_RESERVED) {
            throw $exception;
        }

        // The Server's body for the same refusal, plus Laravel's errors map.
        return response()->json([
            'reason' => $exception->reason(),
            'outcome' => $exception->outcome(),
            'accepted' => false,
            'message' => $exception->getMessage(),
            'errors' => $exception->validationErrors(),
        ], 422);
    }

    private static function commandResponse(CommandResult $result, int $status, ?string $workflowType = null)
    {
        return response()->json(CommandResponse::payload($result, $workflowType), $status);
    }

    private static function updateLookupResponse(UpdateResult $result)
    {
        return response()->json(
            CommandResponse::payload($result),
            $result->updateStatus() === 'accepted' ? 202 : 200,
        );
    }

    private static function activityTaskClaimResponse(string $taskId, ?string $leaseOwner)
    {
        self::guardTaskInScope($taskId);

        $bridge = self::claimBoundActivityTaskBridge();
        if ($bridge === null) {
            return response()->json([
                'claimed' => false,
                'reason' => 'claim_bound_bridge_unavailable',
            ], 501);
        }

        if (! ActivityAttemptClaimToken::canIssue()) {
            return response()->json([
                'claimed' => false,
                'reason' => 'claim_token_unavailable',
            ], 503);
        }

        $payload = $bridge->claimStatus($taskId, $leaseOwner);
        $payload = self::projectWorkerArgumentEnvelope($payload);

        // Only the caller that wins this claim learns the attempt's settlement
        // credential. No other projection carries it.
        $payload['claim_token'] = ($payload['claimed'] ?? false) === true
            && is_string($payload['activity_attempt_id'] ?? null)
                ? ActivityAttemptClaimToken::issue($payload['activity_attempt_id'])
                : null;
        $status = match ($payload['reason']) {
            null => 200,
            'task_not_found' => 404,
            default => 409,
        };

        $response = response()
            ->json($payload, $status)
            ->header('Cache-Control', 'private, no-store');

        if (is_int($payload['retry_after_seconds'] ?? null)) {
            $response->header('Retry-After', (string) $payload['retry_after_seconds']);
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function activityAttemptStatusResponse(array $payload)
    {
        if (($payload['reason'] ?? null) === 'claim_mismatch') {
            $payload['activity_attempt_id'] = null;
        }

        $status = match ($payload['reason'] ?? null) {
            'attempt_not_found' => 404,
            'claim_mismatch' => 409,
            default => 200,
        };

        return response()->json($payload, $status);
    }

    private static function claimBoundActivityTaskBridge(): ?ClaimBoundActivityTaskBridge
    {
        $bridge = app(ActivityTaskBridgeContract::class);

        return $bridge instanceof ClaimBoundActivityTaskBridge ? $bridge : null;
    }

    private static function activityClaimBoundUnavailable(string $attemptId, string $reason)
    {
        return response()->json([
            'recorded' => false,
            'task_id' => $attemptId,
            'reason' => $reason,
            'next_task_id' => null,
        ], 501);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function resolveRequiredActivityClaimToken(array $payload): string
    {
        $token = $payload['claim_token'] ?? null;

        if (! is_string($token) || $token === '' || strlen($token) > 255) {
            throw ValidationException::withMessages([
                'claim_token' => ['The claim_token field must be the non-empty claim_token returned by the claim.'],
            ]);
        }

        return $token;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function activityAttemptOutcomeResponse(array $payload)
    {
        if (($payload['reason'] ?? null) === 'claim_mismatch') {
            $payload['task_id'] = null;
        }

        $status = match ($payload['reason'] ?? null) {
            null => 200,
            'attempt_not_found' => 404,
            default => 409,
        };

        return response()->json($payload, $status);
    }

    private static function workflowTaskBridge(): WorkflowTaskBridgeContract
    {
        return app(WorkflowTaskBridgeContract::class);
    }

    private static function resolveWorkflowLeaseOwner(array $payload): ?string
    {
        if (! array_key_exists('lease_owner', $payload)) {
            return null;
        }

        $leaseOwner = $payload['lease_owner'];

        if (! is_string($leaseOwner)) {
            throw ValidationException::withMessages([
                'lease_owner' => ['The lease_owner field must be a non-empty string up to 255 characters.'],
            ]);
        }

        $leaseOwner = trim($leaseOwner);

        if ($leaseOwner === '' || mb_strlen($leaseOwner) > 255) {
            throw ValidationException::withMessages([
                'lease_owner' => ['The lease_owner field must be a non-empty string up to 255 characters.'],
            ]);
        }

        return $leaseOwner;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function resolveRequiredWorkflowLeaseOwner(array $payload): string
    {
        $leaseOwner = self::resolveWorkflowLeaseOwner($payload);

        if ($leaseOwner === null) {
            throw ValidationException::withMessages([
                'lease_owner' => ['The lease_owner field must be a non-empty string up to 255 characters.'],
            ]);
        }

        return $leaseOwner;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<array{type: string, ...}>
     */
    private static function resolveConditionWaitResolutionClockWaitId(array $payload): ?string
    {
        $waitId = $payload[ConditionWaitResolutionClock::CLAIM_WAIT_FIELD] ?? null;
        if ($waitId === null) {
            return null;
        }
        if (! is_string($waitId) || ! ConditionWaitResolutionClock::wellFormedWaitId($waitId)) {
            throw ValidationException::withMessages([
                ConditionWaitResolutionClock::CLAIM_WAIT_FIELD => [sprintf(
                    'The condition wait ID must be a non-empty string of at most %d characters.',
                    ConditionWaitResolutionClock::MAX_WAIT_ID_LENGTH,
                )],
            ]);
        }

        return $waitId;
    }

    /**
     * A condition wait confirmation can settle the task with no new commands.
     */
    private static function resolveWorkflowTaskCommands(array $payload, bool $allowEmpty = false): array
    {
        if (! array_key_exists('commands', $payload)) {
            throw ValidationException::withMessages([
                'commands' => ['The commands field is required and must be an array.'],
            ]);
        }

        $commands = $payload['commands'];

        if (! is_array($commands) || ! array_is_list($commands)) {
            throw ValidationException::withMessages([
                'commands' => ['The commands field must be an array of command objects.'],
            ]);
        }

        if ($commands === [] && ! $allowEmpty) {
            throw ValidationException::withMessages([
                'commands' => ['At least one command must be provided.'],
            ]);
        }

        foreach ($commands as $index => $command) {
            if (! is_array($command) || ! array_key_exists('type', $command) || ! is_string($command['type'])) {
                throw ValidationException::withMessages([
                    "commands.{$index}" => ['Each command must be an object with a string type field.'],
                ]);
            }
        }

        return $commands;
    }

    /**
     * @param array<string, mixed> $payload
     * @return \Throwable|array<string, mixed>|string
     */
    private static function resolveWorkflowTaskFailure(array $payload): array|string
    {
        if (! array_key_exists('failure', $payload)) {
            throw ValidationException::withMessages([
                'failure' => ['The failure field is required and must be a string or object.'],
            ]);
        }

        $failure = $payload['failure'];

        if (is_string($failure)) {
            return $failure;
        }

        if (! is_array($failure) || ($failure !== [] && array_is_list($failure))) {
            throw ValidationException::withMessages([
                'failure' => ['The failure field must be a string or object.'],
            ]);
        }

        return $failure;
    }

    private static function workflowTaskClaimResponse(string $taskId, ?string $leaseOwner)
    {
        self::guardTaskInScope($taskId);

        $unavailable = self::claimBoundWorkflowTaskBridgeUnavailable($taskId);

        if ($unavailable !== null) {
            return $unavailable;
        }

        if (! WorkflowTaskClaimToken::canIssue()) {
            return response()->json([
                'claimed' => false,
                'task_id' => $taskId,
                'reason' => 'claim_token_unavailable',
            ], 503);
        }

        $payload = self::workflowTaskBridge()->claimStatus($taskId, $leaseOwner);

        // Only the caller that wins this claim learns the task's settlement
        // credential. The lease owner is visible in run views and history
        // exports, so it is not one.
        $bridge = self::workflowTaskBridge();
        if (($payload['claimed'] ?? false) !== true) {
            $payload['claim_token'] = null;
        } elseif (! $bridge instanceof DefaultWorkflowTaskBridge && $bridge instanceof ClaimBoundWorkflowTaskBridge) {
            $payload['claim_token'] = $bridge->issueClaimToken($taskId);
        } else {
            $attempt = self::workflowTaskAttempt($taskId);
            $payload['claim_token'] = $attempt === null ? null : WorkflowTaskClaimToken::issue($taskId, $attempt);
        }

        if (($payload['claimed'] ?? false) === true && $payload['claim_token'] === null) {
            // A claim the caller could never settle must not be reported as won.
            return response()->json([
                'claimed' => false,
                'task_id' => $taskId,
                'reason' => 'claim_token_unavailable',
            ], 503);
        }
        $status = match ($payload['reason']) {
            null => 200,
            'task_not_found' => 404,
            default => 409,
        };

        return response()->json($payload, $status)
            ->header('Cache-Control', 'private, no-store');
    }

    /**
     * The task row as the default bridge stores it, or null when it does not exist.
     */
    private static function storedWorkflowTask(string $taskId): ?WorkflowTask
    {
        /** @var WorkflowTask|null $task */
        $task = ConfiguredV2Models::query('task_model', WorkflowTask::class)->find($taskId);

        return $task;
    }

    private static function workflowTaskAttempt(string $taskId): ?int
    {
        $task = self::storedWorkflowTask($taskId);

        return $task === null || $task->status !== TaskStatus::Leased ? null : (int) $task->attempt_count;
    }

    /**
     * Remote workflow-task settlement is claim-bound only through the default
     * bridge, which owns the task rows the token is checked against. Another
     * bridge cannot prove a claim, so its remote claim and settlement fail closed.
     */
    private static function claimBoundWorkflowTaskBridgeUnavailable(string $taskId)
    {
        $bridge = self::workflowTaskBridge();

        if ($bridge instanceof DefaultWorkflowTaskBridge || $bridge instanceof ClaimBoundWorkflowTaskBridge) {
            return null;
        }

        return response()->json([
            'task_id' => $taskId,
            'claimed' => false,
            'recorded' => false,
            'reason' => 'claim_bound_workflow_bridge_unavailable',
        ], 501);
    }

    /**
     * A remote workflow-task completion, failure or heartbeat must present the
     * claim_token its claim returned for the task's current attempt. A task
     * that is not leased is refused here without reaching the bridge, so a
     * request cannot race a claim. A missing task keeps the bridge's answer.
     *
     * @param array<string, mixed> $payload
     */
    private static function workflowTaskClaimRefusal(string $taskId, array $payload)
    {
        $unavailable = self::claimBoundWorkflowTaskBridgeUnavailable($taskId);

        if ($unavailable !== null) {
            return $unavailable;
        }

        $bridge = self::workflowTaskBridge();

        if (! $bridge instanceof DefaultWorkflowTaskBridge && $bridge instanceof ClaimBoundWorkflowTaskBridge) {
            // A custom claim-bound bridge owns its tasks and their tokens.
            $token = self::requiredWorkflowTaskClaimToken($payload);

            return $bridge->verifiesClaim($taskId, $token) ? null : self::workflowTaskClaimMismatch($taskId);
        }

        $task = self::storedWorkflowTask($taskId);

        if ($task === null) {
            return null;
        }

        if ($task->status !== TaskStatus::Leased) {
            return response()->json([
                'task_id' => $taskId,
                'completed' => false,
                'recorded' => false,
                'renewed' => false,
                'reason' => 'task_not_leased',
                'message' => 'The workflow task is not leased; claim it first.',
            ], 409);
        }

        $token = self::requiredWorkflowTaskClaimToken($payload);

        return WorkflowTaskClaimToken::matches($taskId, (int) $task->attempt_count, $token)
            ? null
            : self::workflowTaskClaimMismatch($taskId);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function requiredWorkflowTaskClaimToken(array $payload): string
    {
        $token = $payload['claim_token'] ?? null;

        if (! is_string($token) || $token === '' || strlen($token) > 255) {
            throw ValidationException::withMessages([
                'claim_token' => ['The claim_token field must be the non-empty claim_token returned by the claim.'],
            ]);
        }

        return $token;
    }

    private static function workflowTaskClaimMismatch(string $taskId)
    {
        return response()->json([
            'task_id' => $taskId,
            'completed' => false,
            'recorded' => false,
            'renewed' => false,
            'reason' => 'claim_token_mismatch',
            'message' => 'The claim_token does not prove the current claim of this workflow task.',
        ], 409);
    }

    /**
     * Executing a ready task claims it in this process. A task another caller
     * already leased runs here only for the caller that proves that claim.
     *
     * @param array<string, mixed> $payload
     */
    private static function workflowTaskExecuteRefusal(string $taskId, array $payload)
    {
        $task = self::storedWorkflowTask($taskId);

        if ($task === null || $task->status !== TaskStatus::Leased) {
            return null;
        }

        $unavailable = self::claimBoundWorkflowTaskBridgeUnavailable($taskId);

        if ($unavailable !== null) {
            return $unavailable;
        }

        $token = $payload['claim_token'] ?? null;

        if (is_string($token) && WorkflowTaskClaimToken::matches($taskId, (int) $task->attempt_count, $token)) {
            return null;
        }

        return response()->json([
            'task_id' => $taskId,
            'executed' => false,
            'reason' => 'claim_token_mismatch',
            'message' => 'The workflow task is leased; only its claim can execute it.',
        ], 409);
    }

    private static function workflowTaskHistoryResponse(string $taskId)
    {
        self::guardTaskInScope($taskId);

        $payload = self::workflowTaskBridge()->historyPayload($taskId);

        if ($payload === null) {
            return response()->json([
                'task_id' => $taskId,
                'reason' => 'task_not_found',
            ], 404);
        }

        $payload = self::projectWorkerArgumentEnvelope($payload);

        return response()->json($payload, 200);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function projectWorkerArgumentEnvelope(array $payload): array
    {
        if (
            array_key_exists('arguments_envelope', $payload)
            && is_array($payload['arguments_envelope'])
        ) {
            $payload['arguments'] = $payload['arguments_envelope'];
        }

        return $payload;
    }

    private static function workflowTaskExecuteResponse(string $taskId)
    {
        self::guardTaskInScope($taskId);

        $payload = self::workflowTaskBridge()->execute($taskId);
        $status = $payload['executed'] ? 200 : 409;

        if ($payload['reason'] === 'claim_failed') {
            $status = 409;
        }

        return response()->json($payload, $status);
    }

    private static function workflowTaskCompleteResponse(string $taskId, Request $request)
    {
        self::guardTaskInScope($taskId);

        $header = $request->header('X-Durable-Workflow-Protocol-Version');
        $protocolVersion = is_string($header) ? $header : '';
        if (! WorkerProtocolVersion::isWellFormed($protocolVersion)) {
            return response()->json(self::protocolCompletionRefusal($taskId, 'invalid_protocol_version'), 400);
        }
        if (! WorkerProtocolVersion::isSupportedRequestVersion($protocolVersion)) {
            return response()->json(self::protocolCompletionRefusal($taskId, 'unsupported_protocol_version'), 400);
        }

        $bridge = self::workflowTaskBridge();
        if (! $bridge instanceof ProtocolAwareWorkflowTaskBridge) {
            return response()->json(
                self::protocolCompletionRefusal($taskId, 'protocol_aware_completion_unavailable'),
                501,
            );
        }

        if (! $bridge instanceof LeaseAwareWorkflowTaskBridge) {
            return response()->json(
                self::protocolCompletionRefusal($taskId, 'lease_aware_completion_unavailable'),
                501,
            );
        }

        $leaseOwner = self::resolveRequiredWorkflowLeaseOwner($request->all());
        $confirmedWaitId = self::resolveConditionWaitResolutionClockWaitId($request->all());
        $commands = self::resolveWorkflowTaskCommands($request->all(), allowEmpty: $confirmedWaitId !== null);
        // Field and protocol errors are reported first; then the request must
        // prove the task's current claim before the bridge runs.
        $refusal = self::workflowTaskClaimRefusal($taskId, $request->all());
        if ($refusal !== null) {
            return $refusal;
        }
        if ($confirmedWaitId === null) {
            $payload = $bridge->completeForLease($taskId, $leaseOwner, $commands, $protocolVersion);
        } elseif ($bridge instanceof DefaultWorkflowTaskBridge) {
            $payload = $bridge->completeForLease($taskId, $leaseOwner, $commands, $protocolVersion, $confirmedWaitId);
        } else {
            // A bridge that cannot record the confirmation must not drop it.
            $payload = self::protocolCompletionRefusal(
                $taskId,
                'condition_wait_resolution_clock_authoring_required'
            );
        }
        $status = match ($payload['reason']) {
            null => 200,
            'task_not_found' => 404,
            'invalid_protocol_version', 'unsupported_protocol_version' => 400,
            'invalid_commands' => 422,
            default => 409,
        };

        return response()->json($payload, $status);
    }

    /**
     * @return array{
     *     completed: false,
     *     task_id: string,
     *     workflow_run_id: null,
     *     run_status: null,
     *     created_task_ids: list<string>,
     *     reason: string,
     * }
     */
    private static function protocolCompletionRefusal(string $taskId, string $reason): array
    {
        return [
            'completed' => false,
            'task_id' => $taskId,
            'workflow_run_id' => null,
            'run_status' => null,
            'created_task_ids' => [],
            'reason' => $reason,
        ];
    }

    /**
     * @param array<string, mixed>|string $failure
     */
    private static function workflowTaskFailResponse(string $taskId, array|string $failure, string $leaseOwner)
    {
        self::guardTaskInScope($taskId);

        $bridge = self::workflowTaskBridge();
        if (! $bridge instanceof LeaseAwareWorkflowTaskBridge) {
            return response()->json([
                'recorded' => false,
                'task_id' => $taskId,
                'reason' => 'lease_aware_failure_unavailable',
                'next_task_id' => null,
            ], 501);
        }

        $payload = $bridge->failForLease($taskId, $leaseOwner, $failure);
        $status = match ($payload['reason']) {
            null => 200,
            'task_not_found' => 404,
            default => 409,
        };

        return response()->json($payload, $status);
    }

    private static function workflowTaskHeartbeatResponse(string $taskId, string $leaseOwner)
    {
        self::guardTaskInScope($taskId);

        $bridge = self::workflowTaskBridge();
        if (! $bridge instanceof LeaseAwareWorkflowTaskBridge) {
            return response()->json([
                'renewed' => false,
                'task_id' => $taskId,
                'lease_expires_at' => null,
                'run_status' => null,
                'run_closed_reason' => null,
                'run_closed_at' => null,
                'task_status' => null,
                'reason' => 'lease_aware_heartbeat_unavailable',
            ], 501);
        }

        $payload = $bridge->heartbeatForLease($taskId, $leaseOwner);
        $status = match ($payload['reason']) {
            null => 200,
            'task_not_found' => 404,
            default => 409,
        };

        return response()->json($payload, $status);
    }

    private static function controlPlane(): WorkflowControlPlane
    {
        return app(WorkflowControlPlane::class);
    }

    private static function describeResponse(string $workflowId, ?string $runId = null)
    {
        $options = [];
        [$found, $namespace] = self::scopedInstanceNamespace($workflowId);

        if (! $found) {
            return response()->json(self::describeNotFoundPayload($workflowId), 404);
        }

        if ($runId !== null) {
            $options['run_id'] = $runId;
        }

        if ($namespace !== null) {
            $options['namespace'] = $namespace;
        }

        $payload = self::controlPlane()->describe($workflowId, $options);

        $status = match (true) {
            $payload['found'] && $payload['run'] !== null => 200,
            $payload['found'] => 200,
            default => 404,
        };

        return response()->json($payload, $status);
    }

    private static function activityTaskPollResponse(
        ?string $connection,
        ?string $queue,
        int $limit,
        ?string $compatibility,
    ) {
        $tasks = self::pollWithinNamespaceScope(
            static fn (?string $namespace): array => ActivityTaskBridge::poll(
                $connection,
                $queue,
                $limit,
                $compatibility,
                $namespace,
            ),
            $limit,
        );
        $tasks = self::applyFairnessReorder(self::FAIRNESS_BUCKET_ACTIVITY_TASK, $queue, $tasks);

        return response()->json([
            'tasks' => $tasks,
        ]);
    }

    private static function workflowTaskPollResponse(
        ?string $connection,
        ?string $queue,
        int $limit,
        ?string $compatibility,
    ) {
        $bridge = self::workflowTaskBridge();
        $tasks = self::pollWithinNamespaceScope(
            static fn (?string $namespace): array => $bridge->poll(
                $connection,
                $queue,
                $limit,
                $compatibility,
                $namespace,
            ),
            $limit,
        );
        $tasks = self::applyFairnessReorder(self::FAIRNESS_BUCKET_WORKFLOW_TASK, $queue, $tasks);

        return response()->json([
            'tasks' => $tasks,
        ]);
    }

    /**
     * Poll once per configured namespace so a shared queue cannot disclose or
     * starve another embedded application's work. The task id check is the
     * authoritative backstop for custom bridge implementations.
     *
     * @param callable(?string): array<int, array<string, mixed>> $poll
     * @return list<array<string, mixed>>
     */
    private static function pollWithinNamespaceScope(callable $poll, int $limit): array
    {
        $scope = NamespaceScope::configured();
        $namespaces = $scope->namespaces();

        if ($namespaces === []) {
            return [];
        }

        $batches = $namespaces === null
            ? [$poll(null)]
            : array_map(static fn (string $namespace): array => $poll($namespace), $namespaces);
        $tasksById = [];

        foreach ($batches as $batch) {
            foreach ($batch as $task) {
                $taskId = $task['task_id'] ?? null;

                if (! is_string($taskId) || ! $scope->admitsHttpTask($taskId)) {
                    continue;
                }

                $tasksById[$taskId] = $task;
            }
        }

        $tasks = array_values($tasksById);
        usort($tasks, static function (array $left, array $right): int {
            $priority = (is_int($left['priority'] ?? null) ? $left['priority'] : TaskPriority::DEFAULT)
                <=> (is_int($right['priority'] ?? null) ? $right['priority'] : TaskPriority::DEFAULT);
            if ($priority !== 0) {
                return $priority;
            }

            $availableAt = (is_string($left['available_at'] ?? null) ? $left['available_at'] : '')
                <=> (is_string($right['available_at'] ?? null) ? $right['available_at'] : '');

            return $availableAt !== 0
                ? $availableAt
                : ((string) ($left['task_id'] ?? '') <=> (string) ($right['task_id'] ?? ''));
        });

        return array_slice($tasks, 0, $limit);
    }

    private static function guardTaskInScope(string $taskId): void
    {
        if (! NamespaceScope::configured()->admitsHttpTask($taskId)) {
            abort(404);
        }
    }

    private static function guardActivityAttemptInScope(string $attemptId): void
    {
        if (! NamespaceScope::configured()->admitsHttpActivityAttempt($attemptId)) {
            abort(404);
        }
    }

    private static function instanceNamespaceInScope(string $workflowId): ?string
    {
        [$found, $namespace] = self::scopedInstanceNamespace($workflowId);

        if (! $found) {
            abort(404);
        }

        return $namespace;
    }

    /**
     * @return array{0: bool, 1: string|null}
     */
    private static function scopedInstanceNamespace(string $workflowId): array
    {
        $query = ConfiguredV2Models::query('instance_model', WorkflowInstance::class)
            ->whereKey($workflowId);
        NamespaceScope::configured()->apply($query);

        /** @var WorkflowInstance|null $instance */
        $instance = $query->first(['id', 'namespace']);

        if (! $instance instanceof WorkflowInstance) {
            return [false, null];
        }

        $namespace = is_string($instance->namespace) && trim($instance->namespace) !== ''
            ? $instance->namespace
            : null;

        return [true, $namespace];
    }

    /**
     * Keep missing and out-of-scope instances indistinguishable without
     * handing an out-of-scope id to a replaceable control-plane adapter.
     *
     * @return array<string, mixed>
     */
    private static function describeNotFoundPayload(string $workflowId): array
    {
        return [
            'found' => false,
            'workflow_instance_id' => $workflowId,
            'workflow_type' => null,
            'workflow_class' => null,
            'business_key' => null,
            'run' => null,
            'run_count' => 0,
            'actions' => [
                'can_signal' => false,
                'can_query' => false,
                'can_update' => false,
                'can_cancel' => false,
                'can_terminate' => false,
                'can_repair' => false,
                'can_archive' => false,
            ],
            'reason' => 'instance_not_found',
        ];
    }

    private static function guardStartInScope(?string $workflowId): void
    {
        $scope = NamespaceScope::configured();
        $configured = config('workflows.v2.namespace');
        $namespace = is_string($configured) && trim($configured) !== '' ? $configured : null;

        if (! $scope->allows($namespace)) {
            abort(404);
        }

        if ($workflowId === null) {
            return;
        }

        /** @var WorkflowInstance|null $instance */
        $instance = ConfiguredV2Models::query('instance_model', WorkflowInstance::class)
            ->whereKey($workflowId)
            ->first(['id', 'namespace']);

        if ($instance instanceof WorkflowInstance
            && ! $scope->allows(is_string($instance->namespace) ? $instance->namespace : null)) {
            abort(404);
        }
    }

    /**
     * Reorder a polled batch by fairness across workload classes within each
     * priority tier and record the chosen dispatches against the shared state
     * store so subsequent polls naturally yield to under-served classes.
     *
     * Workflow-task and activity-task dispatches keep separate fairness
     * buckets (the namespace dimension on TaskFairnessState) so a noisy
     * workflow class does not borrow against an activity class budget on the
     * same queue.
     *
     * @param  list<array{task_id?: string, priority?: int, fairness_key?: ?string, fairness_weight?: int}>  $tasks
     * @return list<array{task_id?: string, priority?: int, fairness_key?: ?string, fairness_weight?: int}>
     */
    private static function applyFairnessReorder(string $bucket, ?string $queue, array $tasks): array
    {
        if (count($tasks) <= 1) {
            return $tasks;
        }

        $bucketQueue = is_string($queue) && $queue !== '' ? $queue : '';

        /** @var TaskFairnessState $state */
        $state = app(TaskFairnessState::class);
        $scheduler = new TaskFairnessScheduler($state);

        $reordered = $scheduler->reorder($bucket, $bucketQueue, $tasks);

        foreach ($reordered as $entry) {
            $class = TaskFairnessKey::classFor(
                isset($entry['fairness_key']) && is_string($entry['fairness_key']) ? $entry['fairness_key'] : null,
            );
            $weight = isset($entry['fairness_weight']) && is_int(
                $entry['fairness_weight']
            ) && $entry['fairness_weight'] >= 1
                ? $entry['fairness_weight']
                : 1;

            $state->recordDispatch($bucket, $bucketQueue, $class, $weight);
        }

        return $reordered;
    }

    /**
     * Operator-facing snapshot of the priority + fairness state for a task
     * queue. Returns the current ready-task counts grouped by priority tier
     * and fairness class, plus the recent-dispatch breakdown so an operator
     * can confirm both that priority is honored under saturation (urgent
     * tiers dominate dispatch counts) and that fairness is applied across
     * classes (counts are roughly balanced subject to declared weights).
     *
     * The workflow-task and activity-task surfaces are reported separately
     * because they keep separate fairness buckets on the dispatch path.
     */
    private static function taskQueuePriorityFairnessResponse(string $queue)
    {
        if ($queue === '') {
            return response()->json([
                'message' => 'The queue path segment must be a non-empty string.',
            ], 422);
        }

        return response()->json([
            'queue' => $queue,
            'workflow_task' => self::priorityFairnessSurface(
                $queue,
                TaskType::Workflow->value,
                self::FAIRNESS_BUCKET_WORKFLOW_TASK,
            ),
            'activity_task' => self::priorityFairnessSurface(
                $queue,
                TaskType::Activity->value,
                self::FAIRNESS_BUCKET_ACTIVITY_TASK,
            ),
        ]);
    }

    /**
     * @return array{
     *     ready_tasks: int,
     *     priority_tiers: list<array{
     *         priority: int,
     *         count: int,
     *         classes: list<array{fairness_key: ?string, count: int, fairness_weight: int}>,
     *     }>,
     *     recent_dispatch: list<array{fairness_key: ?string, score: float}>,
     * }
     */
    private static function priorityFairnessSurface(string $queue, string $taskType, string $bucket): array
    {
        $query = ConfiguredV2Models::query('task_model', WorkflowTask::class)
            ->where('queue', $queue)
            ->where('task_type', $taskType)
            ->where('status', TaskStatus::Ready->value);
        NamespaceScope::configured()->applyToOwnedTasks($query);
        $rows = $query->get(['priority', 'fairness_key', 'fairness_weight']);

        /** @var array<int, array<string, array{fairness_key: ?string, count: int, fairness_weight: int}>> $byPriority */
        $byPriority = [];
        $classKeys = [];
        $total = 0;

        foreach ($rows as $row) {
            $priority = is_int($row->priority) ? $row->priority : TaskPriority::DEFAULT;
            $fairnessKey = is_string($row->fairness_key) && $row->fairness_key !== ''
                ? $row->fairness_key
                : null;
            $weight = is_int($row->fairness_weight) && $row->fairness_weight >= 1
                ? $row->fairness_weight
                : 1;

            $classKey = TaskFairnessKey::classFor($fairnessKey);
            $classKeys[$classKey] = true;
            $byPriority[$priority] ??= [];
            $byPriority[$priority][$classKey] ??= [
                'fairness_key' => $fairnessKey,
                'count' => 0,
                'fairness_weight' => $weight,
            ];
            $byPriority[$priority][$classKey]['count']++;
            $total++;
        }

        ksort($byPriority);

        $tiers = [];
        foreach ($byPriority as $priority => $classes) {
            ksort($classes);
            $tierCount = 0;
            foreach ($classes as $class) {
                $tierCount += $class['count'];
            }

            $tiers[] = [
                'priority' => $priority,
                'count' => $tierCount,
                'classes' => array_values($classes),
            ];
        }

        $recent = [];
        if ($classKeys !== []) {
            /** @var TaskFairnessState $state */
            $state = app(TaskFairnessState::class);
            $snapshot = $state->snapshot($bucket, $queue, array_keys($classKeys));

            foreach ($snapshot as $class => $score) {
                $recent[] = [
                    'fairness_key' => $class === TaskFairnessKey::DEFAULT_CLASS ? null : $class,
                    'score' => $score,
                ];
            }
        }

        return [
            'ready_tasks' => $total,
            'priority_tiers' => $tiers,
            'recent_dispatch' => $recent,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function resolvePollConnection(array $payload): ?string
    {
        $connection = $payload['connection'] ?? null;

        if ($connection !== null && ! is_string($connection)) {
            throw ValidationException::withMessages([
                'connection' => ['The connection field must be a string.'],
            ]);
        }

        return is_string($connection) && $connection !== '' ? $connection : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function resolvePollQueue(array $payload): ?string
    {
        $queue = $payload['queue'] ?? null;

        if ($queue !== null && ! is_string($queue)) {
            throw ValidationException::withMessages([
                'queue' => ['The queue field must be a string.'],
            ]);
        }

        return is_string($queue) && $queue !== '' ? $queue : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function resolvePollLimit(array $payload): int
    {
        $limit = $payload['limit'] ?? 10;

        if (! is_numeric($limit)) {
            throw ValidationException::withMessages([
                'limit' => ['The limit field must be an integer between 1 and 100.'],
            ]);
        }

        return max(1, min((int) $limit, 100));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function resolvePollCompatibility(array $payload): ?string
    {
        $compatibility = $payload['compatibility'] ?? null;

        if ($compatibility !== null && ! is_string($compatibility)) {
            throw ValidationException::withMessages([
                'compatibility' => ['The compatibility field must be a string.'],
            ]);
        }

        return is_string($compatibility) && $compatibility !== '' ? $compatibility : null;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $controlPlaneStartTypes
     */
    private static function controlPlaneStartResponse(array $payload, array $controlPlaneStartTypes)
    {
        $workflowType = $payload['workflow_type'] ?? null;

        if (! is_string($workflowType) || $workflowType === '') {
            throw ValidationException::withMessages([
                'workflow_type' => ['The workflow_type field is required and must be a non-empty string.'],
            ]);
        }

        $workflowType = $controlPlaneStartTypes[$workflowType] ?? null;

        if (! is_string($workflowType)) {
            return response()->json([
                'started' => false,
                'workflow_instance_id' => null,
                'workflow_run_id' => null,
                'workflow_type' => null,
                'outcome' => 'rejected',
                'task_id' => null,
                'reason' => 'workflow_type_not_exposed',
                'message' => null,
            ], 404);
        }

        $instanceId = $payload['instance_id'] ?? null;

        if ($instanceId !== null && ! is_string($instanceId)) {
            throw ValidationException::withMessages([
                'instance_id' => [WorkflowInstanceId::validationMessage('instance_id')],
            ]);
        }

        if (is_string($instanceId)) {
            try {
                WorkflowInstanceId::assertValid($instanceId);
            } catch (LogicException) {
                throw ValidationException::withMessages([
                    'instance_id' => [WorkflowInstanceId::validationMessage('instance_id')],
                ]);
            }
        }

        self::guardStartInScope($instanceId);

        $options = [];

        if (array_key_exists('arguments', $payload)) {
            $options['arguments'] = $payload['arguments'];
        }

        if (is_string($payload['connection'] ?? null)) {
            $options['connection'] = $payload['connection'];
        }

        if (is_string($payload['queue'] ?? null)) {
            $options['queue'] = $payload['queue'];
        }

        if (is_string($payload['business_key'] ?? null)) {
            $options['business_key'] = $payload['business_key'];
        }

        if (is_array($payload['labels'] ?? null)) {
            $options['labels'] = $payload['labels'];
        }

        if (is_array($payload['memo'] ?? null)) {
            $options['memo'] = $payload['memo'];
        }

        if (is_string($payload['duplicate_start_policy'] ?? null)) {
            $options['duplicate_start_policy'] = $payload['duplicate_start_policy'];
        }

        $result = self::controlPlane()->start($workflowType, $instanceId, $options);

        $status = match (true) {
            $result['started'] && $result['outcome'] === 'started_new' => 202,
            $result['started'] => 200,
            default => 409,
        };

        return response()->json($result, $status);
    }
}
