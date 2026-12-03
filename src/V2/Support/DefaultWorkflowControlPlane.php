<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;
use Throwable;
use Workflow\Serializers\AvroValueJsonProjection;
use Workflow\Serializers\CodecRegistry;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\Serializers\Serializer;
use Workflow\V2\CommandContext;
use Workflow\V2\Compensation\Recovery\RecoveryRunAdmission;
use Workflow\V2\Contracts\HistoryProjectionRole;
use Workflow\V2\Contracts\RuntimeSignalControlPlane;
use Workflow\V2\Contracts\WorkflowControlPlane;
use Workflow\V2\Enums\CommandOutcome;
use Workflow\V2\Enums\CommandStatus;
use Workflow\V2\Enums\CommandType;
use Workflow\V2\Enums\DuplicateStartPolicy;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Exceptions\InvalidCommandRequestIdException;
use Workflow\V2\Exceptions\InvalidQueryArgumentsException;
use Workflow\V2\Exceptions\WorkflowExecutionUnavailableException;
use Workflow\V2\Exceptions\WorkflowTaskRepairBusyException;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowLink;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowSearchAttribute;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\UpdateResult;
use Workflow\V2\WorkflowStub;

final class DefaultWorkflowControlPlane implements RuntimeSignalControlPlane, WorkflowControlPlane
{
    public function redrive(string $instanceId, string $failedRunId, array $options = []): array
    {
        $namespace = $this->namespaceOption($options);
        $requestId = is_string($options['request_id'] ?? null) && $options['request_id'] !== ''
            ? $options['request_id']
            : null;
        $result = [
            'accepted' => false,
            'workflow_instance_id' => $instanceId,
            'workflow_run_id' => null,
            'continued_from_run_id' => $failedRunId,
            'resume_step_sequence' => null,
            'task_id' => null,
            'reason' => 'instance_not_found',
            'status' => 404,
        ];
        $task = null;

        if ($requestId !== null && strlen($requestId) > 191) {
            $result['reason'] = 'invalid_request_id';
            $result['status'] = 422;

            return $result;
        }

        ConfiguredV2Models::connection()->transaction(function () use (
            $instanceId,
            $failedRunId,
            $namespace,
            $requestId,
            $options,
            &$result,
            &$task
        ): void {
            $instanceQuery = $this->instanceQuery()
                ->whereKey($instanceId);

            if ($namespace !== null) {
                $instanceQuery->where('namespace', $namespace);
            }

            /** @var WorkflowInstance|null $instance */
            $instance = $instanceQuery->lockForUpdate()
                ->first();

            if (! $instance instanceof WorkflowInstance) {
                return;
            }

            if ($instance->getRawOriginal('native_root_reservation') !== null) {
                $result['reason'] = 'native_root_reservation_requires_original_run';
                $result['status'] = 409;
                return;
            }
            if ($instance->getRawOriginal('native_child_reservation') !== null) {
                $result['reason'] = 'native_child_reservation_requires_original_run';
                $result['status'] = 409;
                return;
            }

            /** @var WorkflowRun|null $source */
            $source = $this->runQuery()
                ->where('workflow_instance_id', $instanceId)
                ->whereKey($failedRunId)
                ->lockForUpdate()
                ->first();

            if (! $source instanceof WorkflowRun) {
                $result['reason'] = 'run_not_found';

                return;
            }

            // Check both immutable copies even for retained redrive lookup. A
            // missing history marker must not hide a command-bound recovery.
            $recoveryReceipt = RecoveryRunAdmission::sourceReceipt($instance, $source);

            /** @var WorkflowLink|null $existingLink */
            $existingLink = WorkflowLink::query()
                ->where('parent_workflow_run_id', $source->id)
                ->where('link_type', 'redrive')
                ->first();

            if ($existingLink instanceof WorkflowLink) {
                if ($recoveryReceipt !== null) {
                    /** @var WorkflowRun|null $target */
                    $target = $this->runQuery()
                        ->where('workflow_instance_id', $instance->id)
                        ->where('namespace', $instance->namespace)
                        ->lockForUpdate()
                        ->find($existingLink->child_workflow_run_id);
                    if (! $target instanceof WorkflowRun
                        || $existingLink->parent_workflow_instance_id !== $instance->id
                        || $existingLink->child_workflow_instance_id !== $instance->id) {
                        throw new LogicException('Recovery redrive successor is outside its canonical instance.');
                    }
                    $targetReceipt = RecoveryRunAdmission::sourceReceipt($instance, $target);
                    if ($targetReceipt === null
                        || ($targetReceipt['operation'] ?? null) !== 'redrive'
                        || ($targetReceipt['intent']['binding_fingerprint'] ?? null)
                            !== $recoveryReceipt['intent']['binding_fingerprint']
                        || ($targetReceipt['intent']['expected_predecessor_run_id'] ?? null) !== $source->id
                        || ($targetReceipt['execution_deadline_at'] ?? null) !== $recoveryReceipt['execution_deadline_at']) {
                        throw new LogicException('Recovery redrive successor does not match its retained admission.');
                    }
                }
                $result = array_merge($result, [
                    'accepted' => true,
                    'workflow_run_id' => $existingLink->child_workflow_run_id,
                    'resume_step_sequence' => $existingLink->sequence,
                    'reason' => null,
                    'status' => 200,
                ]);

                return;
            }

            $currentRun = CurrentRunResolver::forInstance($instance, lockForUpdate: true);

            if ($recoveryReceipt !== null && WorkflowDefinitionFingerprint::currentForRun($source)
                !== $recoveryReceipt['intent']['binding']['definition']) {
                throw new LogicException('Recovery redrive cannot change its authorized workflow definition.');
            }

            $externalFingerprint = $options['external_workflow_definition_fingerprint'] ?? null;
            $eligibility = FailedRunRedriveEligibility::evaluate(
                $source,
                $currentRun,
                is_string($externalFingerprint) ? $externalFingerprint : null,
                allowDefinitionChange: ($options['allow_definition_change'] ?? false) === true,
            );

            if ($eligibility['reason'] !== null || $eligibility['plan'] === null) {
                $result['reason'] = $eligibility['reason'];
                $result['status'] = 409;

                if (isset($eligibility['definition_mismatch'])) {
                    $result['definition_mismatch'] = $eligibility['definition_mismatch'];
                }

                return;
            }

            $plan = $eligibility['plan'];
            $startedPayload = $eligibility['started_payload'];
            $definitionChange = $eligibility['definition_change'] ?? null;
            if ($recoveryReceipt !== null && $definitionChange !== null) {
                throw new LogicException('Recovery redrive cannot change its authorized workflow definition.');
            }
            $successorClass = $definitionChange['workflow_class'] ?? $source->workflow_class;
            // Change provenance describes one transition. A successor that keeps
            // its source's definition records none, even if the source changed.
            unset($startedPayload['definition_changed_from']);

            if ($definitionChange !== null) {
                // The successor runs the corrected definition and records the
                // one it replaced.
                $startedPayload['workflow_class'] = $successorClass;
                $startedPayload['workflow_definition_fingerprint'] = $definitionChange['to'];
                $startedPayload['definition_changed_from'] = $definitionChange['from'];
            }
            $now = now();
            $executionDeadlineAt = $source->execution_deadline_at;
            $runTimeoutSeconds = $source->run_timeout_seconds;
            $runDeadlineAt = $runTimeoutSeconds !== null && $runTimeoutSeconds > 0
                ? $now->copy()
                    ->addSeconds($runTimeoutSeconds)
                : null;

            if ($requestId !== null && WorkflowCommand::query()
                ->where('workflow_instance_id', $instance->id)
                ->where('command_type', CommandType::Redrive->value)
                ->where('request_id', $requestId)
                ->exists()) {
                $result['reason'] = 'request_id_already_used';
                $result['status'] = 409;

                return;
            }

            /** @var WorkflowRun $continuedRun */
            $continuedRun = $this->runQuery()
                ->create([
                    'workflow_instance_id' => $instance->id,
                    'run_number' => $source->run_number + 1,
                    'workflow_class' => $successorClass,
                    'workflow_type' => $source->workflow_type,
                    'namespace' => $source->namespace,
                    'business_key' => $source->business_key,
                    'visibility_labels' => $source->visibility_labels,
                    'status' => RunStatus::Pending->value,
                    'compatibility' => $source->compatibility,
                    'payload_codec' => $source->payload_codec,
                    ...(($protectionVersion = RunPayloadProtection::version($source)) === null ? [] : [
                        'payload_protection_version' => $protectionVersion,
                    ]),
                    'arguments' => $source->arguments,
                    'run_timeout_seconds' => $runTimeoutSeconds,
                    'execution_deadline_at' => $executionDeadlineAt,
                    'run_deadline_at' => $runDeadlineAt,
                    // Only an opted-in run writes the column, so custom run tables without
                    // it keep working until they migrate (#863).
                    ...(($timeoutCleanupWorkDeadline = TimeoutCleanup::workDeadline(
                        $timeoutCleanupAllowance = TimeoutCleanup::allowanceForRun($source),
                        $executionDeadlineAt,
                        $runDeadlineAt,
                    )) === null ? [] : [
                        'timeout_cleanup_work_deadline_at' => $timeoutCleanupWorkDeadline,
                    ]),
                    'connection' => $source->connection,
                    'queue' => $source->queue,
                    'priority' => $source->priority,
                    'fairness_key' => $source->fairness_key,
                    'fairness_weight' => $source->fairness_weight,
                    'started_at' => $now,
                    'last_progress_at' => $now,
                    'last_history_sequence' => 0,
                ]);

            $command = WorkflowCommand::record($instance, $continuedRun, $this->commandAttributes(
                $this->commandContext($options),
                [
                    'command_type' => CommandType::Redrive->value,
                    'target_scope' => 'run',
                    'requested_workflow_run_id' => $source->id,
                    'resolved_workflow_run_id' => $continuedRun->id,
                    'request_id' => $requestId,
                    'status' => CommandStatus::Accepted->value,
                    'outcome' => CommandOutcome::Redriven->value,
                    'payload_codec' => $source->payload_codec,
                    'accepted_at' => $now,
                    'applied_at' => $now,
                ],
            ));

            $recoveryReceipt = RecoveryRunAdmission::carryToRedrive(
                $instance,
                $source,
                $continuedRun,
                $command,
                $recoveryReceipt,
            );

            $link = WorkflowLink::query()->create([
                'link_type' => 'redrive',
                'sequence' => $plan['resume_step_sequence'],
                'parent_workflow_instance_id' => $instance->id,
                'parent_workflow_run_id' => $source->id,
                'child_workflow_instance_id' => $instance->id,
                'child_workflow_run_id' => $continuedRun->id,
                'is_primary_parent' => true,
            ]);

            $instance->forceFill([
                'current_run_id' => $continuedRun->id,
                'run_count' => $continuedRun->run_number,
            ])->save();

            WorkflowHistoryEvent::record($continuedRun, HistoryEventType::StartAccepted, [
                'workflow_command_id' => $command->id,
                'workflow_instance_id' => $instance->id,
                'workflow_run_id' => $continuedRun->id,
                'workflow_class' => $continuedRun->workflow_class,
                'workflow_type' => $continuedRun->workflow_type,
                'outcome' => $command->outcome?->value,
            ], null, $command);

            WorkflowHistoryEvent::record($continuedRun, HistoryEventType::WorkflowStarted, array_merge(
                $startedPayload,
                [
                    'workflow_instance_id' => $instance->id,
                    'workflow_run_id' => $continuedRun->id,
                    'workflow_command_id' => $command->id,
                    'continued_from_run_id' => $source->id,
                    'resume_step_sequence' => $plan['resume_step_sequence'],
                    'recovery_kind' => 'redrive',
                    'execution_deadline_at' => $executionDeadlineAt?->toIso8601String(),
                    'run_deadline_at' => $runDeadlineAt?->toIso8601String(),
                    ...(($timeoutCleanup = TimeoutCleanup::startedPayload(
                        $timeoutCleanupAllowance,
                        $executionDeadlineAt,
                        $runDeadlineAt,
                    )) === null ? [] : [
                        TimeoutCleanup::STARTED_KEY => $timeoutCleanup,
                    ]),
                    'replayed_started_at' => is_string($startedPayload['replayed_started_at'] ?? null)
                        ? $startedPayload['replayed_started_at']
                        : RedriveReplayClock::formatRecordedAt($source->started_at),
                    'workflow_link_id' => $link->id,
                    ...($recoveryReceipt === null ? [] : [
                        'compensation_recovery' => $recoveryReceipt,
                    ]),
                ],
            ), null, $command);

            // Messages the source consumed stay consumed for the successor, and
            // messages still pending on the source move to it (#1013).
            (new MessageService())->transferMessagesToContinuedRun($source, $continuedRun);

            app(MemoUpsertService::class)->copyForRedrive($source, $continuedRun);
            app(SearchAttributeUpsertService::class)->copyForRedrive($source, $continuedRun);

            foreach (FailedRunRedrivePlan::successorEvents($plan, $source->id) as $reusedEvent) {
                WorkflowHistoryEvent::record($continuedRun, $reusedEvent['event_type'], $reusedEvent['payload']);
            }

            /** @var WorkflowTask $task */
            $task = $this->taskQuery()
                ->create([
                    'workflow_run_id' => $continuedRun->id,
                    'namespace' => $continuedRun->namespace,
                    'task_type' => TaskType::Workflow->value,
                    'status' => TaskStatus::Ready->value,
                    'available_at' => $now,
                    'payload' => [],
                    'connection' => $continuedRun->connection,
                    'queue' => $continuedRun->queue,
                    'compatibility' => $continuedRun->compatibility,
                    'priority' => $continuedRun->priority,
                    'fairness_key' => $continuedRun->fairness_key,
                    'fairness_weight' => $continuedRun->fairness_weight,
                ]);

            $result = array_merge($result, [
                'accepted' => true,
                'workflow_run_id' => $continuedRun->id,
                'resume_step_sequence' => $plan['resume_step_sequence'],
                'task_id' => $task->id,
                'reason' => null,
                'status' => 202,
            ]);
        }, self::storageTransactionAttempts());

        if ($task instanceof WorkflowTask) {
            try {
                TaskDispatcher::dispatch($task);
            } catch (Throwable) {
                // The durable task remains available for the next poll cycle.
            }
        }

        return $result;
    }

    public function start(string $workflowType, ?string $instanceId = null, array $options = []): array
    {
        if (($options['timeout_cleanup_seconds'] ?? null) !== null) {
            return [
                'accepted' => false,
                'workflow_instance_id' => $instanceId,
                'workflow_run_id' => null,
                'task_id' => null,
                'reason' => 'timeout_cleanup_not_supported',
                'status' => 422,
            ];
        }

        $resolvedClass = $this->tryResolveWorkflowClass($workflowType);
        $arguments = $options['arguments'] ?? null;
        $payloadCodec = isset($options['payload_codec']) && is_string(
            $options['payload_codec']
        ) && $options['payload_codec'] !== ''
            ? CodecRegistry::canonicalize($options['payload_codec'])
            : CodecRegistry::defaultCodec();
        $connection = $options['connection'] ?? null;
        $queue = $options['queue'] ?? null;
        $businessKey = $options['business_key'] ?? null;
        $labels = $options['labels'] ?? null;
        $memo = $options['memo'] ?? null;
        $searchAttributes = $options['search_attributes'] ?? null;
        $searchAttributeTypes = self::normalizeSearchAttributeTypes($options['search_attribute_types'] ?? null);
        $namespace = $this->resolveNamespace($options);
        $commandContext = $this->commandContext($options);
        $executionTimeoutSeconds = isset($options['execution_timeout_seconds']) ? (int) $options['execution_timeout_seconds'] : null;
        $runTimeoutSeconds = isset($options['run_timeout_seconds']) ? (int) $options['run_timeout_seconds'] : null;
        $duplicatePolicy = ($options['duplicate_start_policy'] ?? null) === 'return_existing_active'
            ? DuplicateStartPolicy::ReturnExistingActive
            : DuplicateStartPolicy::RejectDuplicate;
        $pinnedCompatibility = self::normalizeCompatibilityOption($options);
        $priority = TaskPriority::normalize($options['priority'] ?? null);
        $fairnessKey = TaskFairnessKey::normalize($options['fairness_key'] ?? null);
        $fairnessWeight = TaskFairnessKey::normalizeWeight($options['fairness_weight'] ?? null);
        $serviceCallIdentity = ServiceCallEffectIdentity::fromOptions($options);
        $serviceCallToken = ! $serviceCallIdentity instanceof ServiceCallEffectIdentity
            ? null
            : $serviceCallIdentity->storageToken();

        $workflowClass = $resolvedClass ?? $workflowType;
        $externalFingerprint = is_string($options['external_workflow_definition_fingerprint'] ?? null)
            ? trim($options['external_workflow_definition_fingerprint'])
            : null;

        /** @var WorkflowCommand|null $command */
        $command = null;
        $task = null;
        $instance = null;
        $protectedRunId = null;
        $storedArguments = null;

        $recordStart = function () use (
            $workflowType,
            $workflowClass,
            $resolvedClass,
            $externalFingerprint,
            $instanceId,
            $arguments,
            $connection,
            $queue,
            $businessKey,
            $labels,
            $memo,
            $searchAttributes,
            $searchAttributeTypes,
            $namespace,
            $commandContext,
            $executionTimeoutSeconds,
            $runTimeoutSeconds,
            $duplicatePolicy,
            $payloadCodec,
            $pinnedCompatibility,
            $priority,
            $fairnessKey,
            $fairnessWeight,
            $serviceCallToken,
            &$command,
            &$task,
            &$instance,
            &$protectedRunId,
            &$storedArguments,
        ): void {
            $command = null;
            $task = null;
            $instance = null;

            $instance = $this->resolveOrCreateInstance($workflowType, $workflowClass, $instanceId, $namespace);

            if ($serviceCallToken !== null) {
                /** @var WorkflowCommand|null $existing */
                $existing = ConfiguredV2Models::query('command_model', WorkflowCommand::class)
                    ->where('workflow_instance_id', $instance->id)
                    ->where('command_type', CommandType::Start->value)
                    ->where('request_id', $serviceCallToken)
                    ->lockForUpdate()
                    ->first();
                if ($existing instanceof WorkflowCommand) {
                    $protectedRunId = $existing->workflow_run_id;
                    RunPayloadProtection::refuseUnsupported($existing->run);
                    $command = $existing;

                    return;
                }
            }

            $currentRun = CurrentRunResolver::forInstance($instance, lockForUpdate: true);
            $protectedRunId = $currentRun?->id;
            RunPayloadProtection::refuseUnsupported($currentRun);
            CurrentRunResolver::syncPointer($instance, $currentRun);

            if (is_string($arguments)) {
                $arguments = $storedArguments ??= ExternalPayloads::externalizeForNamespace(
                    $arguments,
                    $payloadCodec,
                    $namespace,
                );
            }

            if ($currentRun instanceof WorkflowRun) {
                $canReturnExisting = $duplicatePolicy === DuplicateStartPolicy::ReturnExistingActive
                    && in_array(
                        $currentRun->status,
                        [RunStatus::Pending, RunStatus::Running, RunStatus::Waiting],
                        true
                    );

                $command = WorkflowCommand::record($instance, $currentRun, $this->commandAttributes($commandContext, [
                    'command_type' => CommandType::Start->value,
                    'target_scope' => 'instance',
                    'status' => $canReturnExisting
                        ? CommandStatus::Accepted->value
                        : CommandStatus::Rejected->value,
                    'outcome' => $canReturnExisting
                        ? CommandOutcome::ReturnedExistingActive->value
                        : CommandOutcome::RejectedDuplicate->value,
                    'payload_codec' => $currentRun->payload_codec ?? $payloadCodec,
                    'payload' => is_string($arguments) ? $arguments : null,
                    'rejection_reason' => $canReturnExisting ? null : 'instance_already_started',
                    'accepted_at' => $canReturnExisting ? now() : null,
                    'applied_at' => $canReturnExisting ? now() : null,
                    'rejected_at' => $canReturnExisting ? null : now(),
                ]));

                WorkflowHistoryEvent::record($currentRun, $canReturnExisting
                    ? HistoryEventType::StartAccepted
                    : HistoryEventType::StartRejected, [
                        'workflow_command_id' => $command->id,
                        'workflow_instance_id' => $instance->id,
                        'workflow_run_id' => $currentRun->id,
                        'workflow_class' => $currentRun->workflow_class,
                        'workflow_type' => $currentRun->workflow_type,
                        'business_key' => $currentRun->business_key,
                        'visibility_labels' => $currentRun->visibility_labels,
                        'memo' => AvroValueJsonProjection::project($currentRun->typedMemos()),
                        'search_attributes' => $currentRun->typedSearchAttributes(),
                        'outcome' => $command->outcome?->value,
                        'rejection_reason' => $command->rejection_reason,
                    ], null, $command);

                $this->projectRun(
                    $currentRun->fresh(
                        ['instance', 'tasks', 'activityExecutions', 'timers', 'failures', 'historyEvents']
                    ) ?? $currentRun
                );

                return;
            }

            $commandContract = $resolvedClass !== null
                ? RunCommandContract::snapshot($resolvedClass)
                : null;

            $fingerprint = $resolvedClass !== null
                ? WorkflowDefinition::fingerprint($resolvedClass)
                : ($externalFingerprint !== '' ? $externalFingerprint : null);

            if ($resolvedClass !== null && $connection === null) {
                $connection = $this->classPropertyDefault($resolvedClass, 'connection');
            }

            if ($resolvedClass !== null && $queue === null) {
                $queue = $this->classPropertyDefault($resolvedClass, 'queue');
            }

            $startBlockedReason = WorkflowStartGate::blockedReason(
                WorkerCompatibility::current(),
                $connection,
                $queue,
            );

            if ($startBlockedReason !== null) {
                $blockedMessage = WorkflowStartGate::blockedMessage(
                    sprintf('Workflow instance [%s] cannot start.', $instance->id),
                    WorkerCompatibility::current(),
                    $connection,
                    $queue,
                ) ?? sprintf('Workflow instance [%s] cannot start.', $instance->id);

                $command = WorkflowCommand::record($instance, null, $this->commandAttributes($commandContext, [
                    'command_type' => CommandType::Start->value,
                    'target_scope' => 'instance',
                    'status' => CommandStatus::Rejected->value,
                    'outcome' => CommandOutcome::RejectedCompatibilityBlocked->value,
                    'payload_codec' => CodecRegistry::defaultCodec(),
                    'payload' => Serializer::serializeWithCodec(CodecRegistry::defaultCodec(), array_filter([
                        'reason' => $startBlockedReason,
                        'message' => $blockedMessage,
                        'arguments_blob' => is_string($arguments) ? $arguments : null,
                    ], static fn (mixed $value): bool => $value !== null)),
                    'rejection_reason' => $startBlockedReason,
                    'rejected_at' => now(),
                ]));

                return;
            }

            if ($instance->workflow_class !== $workflowClass) {
                $instance->forceFill([
                    'workflow_class' => $workflowClass,
                ])->save();
            }

            $startedAt = now();
            $executionDeadlineAt = $executionTimeoutSeconds !== null && $executionTimeoutSeconds > 0
                ? $startedAt->copy()
                    ->addSeconds($executionTimeoutSeconds)
                : null;
            $runDeadlineAt = $runTimeoutSeconds !== null && $runTimeoutSeconds > 0
                ? $startedAt->copy()
                    ->addSeconds($runTimeoutSeconds)
                : null;

            /** @var WorkflowRun $run */
            $run = $this->runQuery()
                ->create([
                    'workflow_instance_id' => $instance->id,
                    'run_number' => $instance->run_count + 1,
                    'workflow_class' => $workflowClass,
                    'workflow_type' => $workflowType,
                    'namespace' => $namespace,
                    'business_key' => $businessKey ?? $instance->business_key,
                    'visibility_labels' => $labels ?? (is_array(
                        $instance->visibility_labels
                    ) ? $instance->visibility_labels : null),
                    'run_timeout_seconds' => $runTimeoutSeconds,
                    'execution_deadline_at' => $executionDeadlineAt,
                    'run_deadline_at' => $runDeadlineAt,
                    'status' => RunStatus::Pending->value,
                    'compatibility' => $pinnedCompatibility ?? WorkerCompatibility::current(),
                    'payload_codec' => $payloadCodec,
                    'arguments' => is_string($arguments) ? $arguments : null,
                    'connection' => $connection,
                    'queue' => $queue,
                    'priority' => $priority,
                    'fairness_key' => $fairnessKey,
                    'fairness_weight' => $fairnessWeight,
                    'started_at' => $startedAt,
                    'last_progress_at' => $startedAt,
                    'last_history_sequence' => 0,
                ]);

            $this->seedTypedVisibilityMetadata(
                $run,
                is_array($memo) ? $memo : null,
                is_array($searchAttributes) ? $searchAttributes : null,
                $searchAttributeTypes,
            );

            $command = WorkflowCommand::record($instance, $run, $this->commandAttributes($commandContext, [
                'command_type' => CommandType::Start->value,
                'target_scope' => 'instance',
                'status' => CommandStatus::Accepted->value,
                'outcome' => CommandOutcome::StartedNew->value,
                'payload_codec' => $payloadCodec,
                'payload' => is_string($arguments) ? $arguments : null,
                'accepted_at' => now(),
                'applied_at' => now(),
            ]));

            $instance->forceFill([
                'current_run_id' => $run->id,
                'business_key' => $run->business_key,
                'visibility_labels' => $run->visibility_labels,
                'memo' => $run->typedMemos(),
                'execution_timeout_seconds' => $executionTimeoutSeconds,
                'started_at' => $startedAt,
                'run_count' => $run->run_number,
            ])->save();

            $memoPayload = self::visibilityMetadataPayload($memo);
            $searchAttributesPayload = self::visibilityMetadataPayload($searchAttributes);

            WorkflowHistoryEvent::record($run, HistoryEventType::StartAccepted, [
                'workflow_command_id' => $command->id,
                'workflow_instance_id' => $instance->id,
                'workflow_run_id' => $run->id,
                'workflow_class' => $run->workflow_class,
                'workflow_type' => $run->workflow_type,
                'business_key' => $run->business_key,
                'visibility_labels' => $run->visibility_labels,
                'memo' => $memoPayload,
                'search_attributes' => $searchAttributesPayload,
                'outcome' => $command->outcome?->value,
            ], null, $command);

            $startedPayload = array_filter([
                'workflow_class' => $run->workflow_class,
                'workflow_type' => $run->workflow_type,
                'workflow_instance_id' => $instance->id,
                'workflow_run_id' => $run->id,
                'workflow_command_id' => $command->id,
                'business_key' => $run->business_key,
                'visibility_labels' => $run->visibility_labels,
                'memo' => $memoPayload,
                'search_attributes' => $searchAttributesPayload,
                'execution_timeout_seconds' => $executionTimeoutSeconds,
                'run_timeout_seconds' => $runTimeoutSeconds,
                'execution_deadline_at' => $executionDeadlineAt?->toIso8601String(),
                'run_deadline_at' => $runDeadlineAt?->toIso8601String(),
                'workflow_definition_fingerprint' => $fingerprint,
                'workflow_definition_fingerprint_source' => $resolvedClass === null && $fingerprint !== null
                    ? 'worker'
                    : null,
            ], static fn (mixed $v): bool => $v !== null);

            if ($commandContract !== null) {
                $startedPayload['declared_queries'] = $commandContract['queries'];
                $startedPayload['declared_query_contracts'] = $commandContract['query_contracts'];
                $startedPayload['declared_signals'] = $commandContract['signals'];
                $startedPayload['declared_signal_contracts'] = $commandContract['signal_contracts'];
                $startedPayload['declared_updates'] = $commandContract['updates'];
                $startedPayload['declared_update_contracts'] = $commandContract['update_contracts'];
                $startedPayload['declared_entry_method'] = $commandContract['entry_method'];
                $startedPayload['declared_entry_mode'] = $commandContract['entry_mode'];
                $startedPayload['declared_entry_declaring_class'] = $commandContract['entry_declaring_class'];
            }

            WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowStarted, $startedPayload, null, $command);

            /** @var WorkflowTask $task */
            $task = $this->taskQuery()
                ->create([
                    'workflow_run_id' => $run->id,
                    'namespace' => $namespace,
                    'task_type' => TaskType::Workflow->value,
                    'status' => TaskStatus::Ready->value,
                    'available_at' => now(),
                    'payload' => [],
                    'connection' => $run->connection,
                    'queue' => $run->queue,
                    'compatibility' => $run->compatibility,
                    'priority' => $run->priority ?? $priority,
                    'fairness_key' => $run->fairness_key ?? $fairnessKey,
                    'fairness_weight' => $run->fairness_weight ?? $fairnessWeight,
                ]);
        };

        try {
            ConfiguredV2Models::connection()->transaction($recordStart, self::storageTransactionAttempts());
        } catch (PayloadProtectionException $exception) {
            return [
                'started' => false,
                'workflow_instance_id' => $instance?->id ?? ($instanceId ?? ''),
                'workflow_run_id' => $protectedRunId,
                'workflow_type' => $workflowType,
                'outcome' => 'unknown',
                'task_id' => null,
                'reason' => $exception->getMessage(),
                'message' => $exception->getMessage(),
                'status' => 409,
            ];
        }

        if ($task instanceof WorkflowTask) {
            try {
                TaskDispatcher::dispatch($task);
            } catch (Throwable) {
                // Dispatch is a delivery hint; the durable task is already persisted
                // and will be picked up by the next poll cycle even if queue dispatch
                // fails (e.g. sync driver in server environments).
            }
        }

        $accepted = $command instanceof WorkflowCommand
            && $command->status === CommandStatus::Accepted;

        return [
            'started' => $accepted,
            'workflow_instance_id' => $instance instanceof WorkflowInstance ? $instance->id : ($instanceId ?? ''),
            'workflow_run_id' => $command?->workflow_run_id,
            'workflow_type' => $workflowType,
            'outcome' => $command?->outcome?->value ?? 'unknown',
            'task_id' => $task instanceof WorkflowTask ? $task->id : null,
            'reason' => $accepted ? null : ($command?->rejection_reason ?? 'start_failed'),
            'message' => $accepted ? null : $command?->commandMessage(),
        ];
    }

    public function signal(string $instanceId, string $name, array $options = []): array
    {
        return $this->deliverSignal($instanceId, $name, $options, false);
    }

    public function runtimeSignal(string $instanceId, string $name, array $options = []): array
    {
        return $this->deliverSignal($instanceId, $name, $options, true);
    }

    public function query(string $instanceId, string $name, array $options = []): array
    {
        $loaded = $this->loadControlPlaneWorkflow($instanceId, $options);

        if (($loaded['error'] ?? null) !== null) {
            return $loaded['error'];
        }

        $stub = $loaded['workflow'] ?? null;

        if (! $stub instanceof WorkflowStub) {
            return [
                'success' => false,
                'workflow_instance_id' => $instanceId,
                'workflow_id' => $instanceId,
                'result' => null,
                'reason' => 'instance_not_found',
                'status' => 404,
            ];
        }

        $queryName = $stub->resolveQueryTarget($name)['name'] ?? null;

        if ($queryName === null) {
            return [
                'success' => false,
                'workflow_instance_id' => $instanceId,
                'workflow_id' => $instanceId,
                'run_id' => $stub->runId(),
                'target_scope' => 'instance',
                'query_name' => $name,
                'result' => null,
                'reason' => 'query_not_found',
                'message' => sprintf('Workflow query [%s] is not declared on workflow [%s].', $name, $instanceId),
                'status' => 404,
            ];
        }

        try {
            $result = $stub->queryWithArguments($name, $this->commandArguments($options), supportsProtection: false);
        } catch (InvalidQueryArgumentsException $exception) {
            return [
                'success' => false,
                'workflow_instance_id' => $instanceId,
                'workflow_id' => $instanceId,
                'run_id' => $stub->runId(),
                'target_scope' => 'instance',
                'query_name' => $exception->queryName(),
                'result' => null,
                'reason' => 'invalid_query_arguments',
                'message' => $exception->getMessage(),
                'validation_errors' => $exception->validationErrors(),
                'status' => 422,
            ];
        } catch (WorkflowExecutionUnavailableException $exception) {
            return [
                'success' => false,
                'workflow_instance_id' => $instanceId,
                'workflow_id' => $instanceId,
                'run_id' => $stub->runId(),
                'target_scope' => 'instance',
                'query_name' => $exception->targetName(),
                'result' => null,
                'reason' => $exception->blockedReason(),
                'blocked_reason' => $exception->blockedReason(),
                'message' => $exception->getMessage(),
                'status' => 409,
            ];
        } catch (LogicException|PayloadProtectionException $exception) {
            return [
                'success' => false,
                'workflow_instance_id' => $instanceId,
                'workflow_id' => $instanceId,
                'run_id' => $stub->runId(),
                'target_scope' => 'instance',
                'query_name' => $queryName,
                'result' => null,
                'reason' => $exception instanceof PayloadProtectionException
                    ? $exception->getMessage()
                    : 'query_rejected',
                'message' => $exception->getMessage(),
                'status' => 409,
            ];
        }

        $codec = $stub->payloadCodec();

        return [
            'success' => true,
            'workflow_instance_id' => $instanceId,
            'workflow_id' => $instanceId,
            'run_id' => $stub->runId(),
            'target_scope' => 'instance',
            'query_name' => $queryName,
            'result' => $result,
            'result_envelope' => $result !== null ? [
                'codec' => $codec,
                'blob' => Serializer::serializeWithCodec($codec, $result),
            ] : null,
            'reason' => null,
            'status' => 200,
        ];
    }

    public function update(string $instanceId, string $name, array $options = []): array
    {
        $loaded = $this->loadControlPlaneWorkflow($instanceId, $options);
        $stub = $loaded['workflow'] ?? null;
        $error = $loaded['error'] ?? null;

        if ($error !== null || ! $stub instanceof WorkflowStub) {
            return $error ?? $this->notFoundControlPlaneResult($instanceId, 'update_id');
        }

        $waitFor = array_key_exists('wait_for', $options)
            ? UpdateWaitPolicy::requestedWaitFor($options['wait_for'])
            : UpdateWaitPolicy::WAIT_FOR_ACCEPTED;

        try {
            $stub = $this->withRequestIdOption($stub->withCommandContext($this->commandContext($options)), $options);

            if (($options['wait_timeout_seconds'] ?? null) !== null && $waitFor !== UpdateWaitPolicy::WAIT_FOR_ACCEPTED) {
                $stub = $stub->withUpdateWaitTimeout(
                    UpdateWaitPolicy::requestedTimeoutSeconds($options['wait_timeout_seconds'] ?? null),
                );
            }

            $arguments = $this->commandArguments($options);
            $result = $waitFor === UpdateWaitPolicy::WAIT_FOR_ACCEPTED
                ? $stub->submitUpdateWithArguments($name, $arguments, supportsProtection: false)
                : $stub->attemptUpdateWithArguments($name, $arguments, supportsProtection: false);
        } catch (InvalidCommandRequestIdException $exception) {
            return $this->invalidRequestIdResult($instanceId, $exception);
        } catch (PayloadProtectionException $exception) {
            return [
                'accepted' => false,
                'workflow_instance_id' => $instanceId,
                'workflow_id' => $instanceId,
                'run_id' => $stub->runId(),
                'update_id' => null,
                'update_name' => $name,
                'reason' => $exception->getMessage(),
                'status' => 409,
            ];
        }

        return array_merge(
            CommandResponse::payload($result),
            [
                'accepted' => $result->accepted(),
                'workflow_instance_id' => $instanceId,
                'update_id' => $result->updateId(),
                'update_name' => $result->updateName() ?? $name,
                'command_reason' => $result->reason(),
                'reason' => $result->rejected() ? $result->rejectionReason() : null,
                'status' => $this->updateStatus($result),
            ],
        );
    }

    public function cancel(string $instanceId, array $options = []): array
    {
        $loaded = $this->loadControlPlaneWorkflow($instanceId, $options);

        if (($loaded['error'] ?? null) !== null) {
            return $loaded['error'];
        }

        $stub = $loaded['workflow'] ?? null;

        if (! $stub instanceof WorkflowStub) {
            return $this->notFoundControlPlaneResult($instanceId, 'workflow_command_id');
        }

        $reason = is_string($options['reason'] ?? null) ? $options['reason'] : null;

        $result = $stub
            ->withCommandContext($this->commandContext($options))
            ->attemptCancel($reason);

        return array_merge(
            CommandResponse::payload($result),
            [
                'accepted' => $result->accepted(),
                'workflow_instance_id' => $instanceId,
                'workflow_command_id' => $result->commandId(),
                'command_reason' => $result->reason(),
                'reason' => $result->rejected() ? $result->rejectionReason() : null,
                'status' => $result->accepted() ? 200 : 409,
            ],
        );
    }

    public function terminate(string $instanceId, array $options = []): array
    {
        $loaded = $this->loadControlPlaneWorkflow($instanceId, $options);

        if (($loaded['error'] ?? null) !== null) {
            return $loaded['error'];
        }

        $stub = $loaded['workflow'] ?? null;

        if (! $stub instanceof WorkflowStub) {
            return $this->notFoundControlPlaneResult($instanceId, 'workflow_command_id');
        }

        $reason = is_string($options['reason'] ?? null) ? $options['reason'] : null;

        $result = $stub
            ->withCommandContext($this->commandContext($options))
            ->attemptTerminate($reason);

        return array_merge(
            CommandResponse::payload($result),
            [
                'accepted' => $result->accepted(),
                'workflow_instance_id' => $instanceId,
                'workflow_command_id' => $result->commandId(),
                'command_reason' => $result->reason(),
                'reason' => $result->rejected() ? $result->rejectionReason() : null,
                'status' => $result->accepted() ? 200 : 409,
            ],
        );
    }

    public function repair(string $instanceId, array $options = []): array
    {
        $loaded = $this->loadControlPlaneWorkflow($instanceId, $options);

        if (($loaded['error'] ?? null) !== null) {
            return $loaded['error'];
        }

        $stub = $loaded['workflow'] ?? null;

        if (! $stub instanceof WorkflowStub) {
            return $this->notFoundControlPlaneResult($instanceId, 'workflow_command_id');
        }

        $stub = $stub->withCommandContext($this->commandContext($options));
        $retryTaskId = $options['retry_task_id'] ?? null;
        $requestId = $options['request_id'] ?? null;
        if ($retryTaskId !== null && (! is_string($retryTaskId) || ! is_string($requestId))) {
            throw new \InvalidArgumentException('A targeted repair needs a retry task ID and a request ID.');
        }

        try {
            $result = is_string($retryTaskId) && is_string($requestId)
                ? $stub->attemptFaultBackoffRepair($retryTaskId, $requestId)
                : $stub->attemptRepair();
        } catch (WorkflowTaskRepairBusyException) {
            // A concurrent claim can change the decision. Leave this key free
            // to retry once the run or task lock is released.
            return [
                'accepted' => false,
                'workflow_instance_id' => $instanceId,
                'workflow_command_id' => null,
                'request_id' => $requestId,
                'retained' => false,
                'reason' => 'retry_task_busy',
                'status' => 409,
            ];
        }

        $receipt = $retryTaskId === null ? [] : [
            'request_id' => $requestId,
            'retained' => $result->retained(),
            'intent_verified' => $result->intentVerified(),
            ...($result->conflict() ?? []),
        ];

        return array_merge(
            CommandResponse::payload($result),
            $receipt,
            [
                'accepted' => $result->accepted(),
                'workflow_instance_id' => $instanceId,
                'workflow_command_id' => $result->requestIdConflict() ? null : $result->commandId(),
                'command_reason' => $result->reason(),
                'reason' => $result->rejected() ? $result->rejectionReason() : null,
                'status' => $result->accepted() ? 200 : 409,
            ],
        );
    }

    public function archive(string $instanceId, array $options = []): array
    {
        $loaded = $this->loadControlPlaneWorkflow($instanceId, $options);

        if (($loaded['error'] ?? null) !== null) {
            return $loaded['error'];
        }

        $stub = $loaded['workflow'] ?? null;

        if (! $stub instanceof WorkflowStub) {
            return $this->notFoundControlPlaneResult($instanceId, 'workflow_command_id');
        }

        $reason = is_string($options['reason'] ?? null) ? $options['reason'] : null;

        $result = $stub
            ->withCommandContext($this->commandContext($options))
            ->attemptArchive($reason);

        return array_merge(
            CommandResponse::payload($result),
            [
                'accepted' => $result->accepted(),
                'workflow_instance_id' => $instanceId,
                'workflow_command_id' => $result->commandId(),
                'command_reason' => $result->reason(),
                'reason' => $result->rejected() ? $result->rejectionReason() : null,
                'status' => $result->accepted() ? 200 : 409,
            ],
        );
    }

    public function describe(string $instanceId, array $options = []): array
    {
        $runId = $options['run_id'] ?? null;
        $namespace = $this->namespaceOption($options);

        $notFound = [
            'found' => false,
            'workflow_instance_id' => $instanceId,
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

        try {
            $query = $this->instanceQuery()
                ->with('currentRun');

            if ($namespace !== null) {
                $query->where('namespace', $namespace);
            }

            /** @var \Workflow\V2\Models\WorkflowInstance $instance */
            $instance = $query->findOrFail($instanceId);
        } catch (ModelNotFoundException) {
            return $notFound;
        }

        try {
            $run = is_string($runId)
                ? SelectedRunLocator::forInstanceOrFail($instance, $runId, ['summary'])
                : SelectedRunLocator::forInstanceOrFail($instance, null, ['summary']);
        } catch (ModelNotFoundException) {
            return array_merge($notFound, [
                'found' => true,
                'workflow_type' => $instance->workflow_type,
                'workflow_class' => $instance->workflow_class,
                'business_key' => $instance->business_key ?? null,
                'run_count' => (int) $instance->run_count,
                'reason' => 'run_not_found',
            ]);
        }

        $summary = $run->summary;
        $currentRun = $instance->currentRun;
        $isCurrentRun = $currentRun !== null && $currentRun->id === $run->id;
        $isOpen = ! $run->status->isTerminal();
        $protected = RunPayloadProtection::version($run) !== null;
        $classResolvable = $this->tryResolveWorkflowClass(
            $instance->workflow_type ?? $instance->workflow_class,
        ) !== null;
        $startedEvent = $run->historyEvents()
            ->where('event_type', HistoryEventType::WorkflowStarted->value)
            ->first();
        $startedPayload = $startedEvent instanceof WorkflowHistoryEvent && is_array($startedEvent->payload)
            ? $startedEvent->payload
            : [];
        $timeoutCleanup = TimeoutCleanup::observe($run, $startedPayload);
        $redriveBlockedReason = FailedRunRedriveEligibility::blockedReason($run, $currentRun);

        return [
            'found' => true,
            'workflow_instance_id' => $instance->id,
            'workflow_type' => $instance->workflow_type,
            'workflow_class' => $instance->workflow_class,
            'namespace' => $instance->namespace ?? null,
            'business_key' => $instance->business_key ?? null,
            'execution_timeout_seconds' => $instance->execution_timeout_seconds !== null
                ? (int) $instance->execution_timeout_seconds
                : null,
            'run' => [
                'workflow_run_id' => $run->id,
                'run_number' => (int) $run->run_number,
                'continued_from_run_id' => is_string($startedPayload['continued_from_run_id'] ?? null)
                    ? $startedPayload['continued_from_run_id']
                    : null,
                'resume_step_sequence' => is_int($startedPayload['resume_step_sequence'] ?? null)
                    ? $startedPayload['resume_step_sequence']
                    : null,
                'recovery_kind' => is_string($startedPayload['recovery_kind'] ?? null)
                    ? $startedPayload['recovery_kind']
                    : null,
                'definition_changed_from' => is_string($startedPayload['definition_changed_from'] ?? null)
                    ? $startedPayload['definition_changed_from']
                    : null,
                'is_current_run' => $isCurrentRun,
                'status' => $run->status->value,
                'status_bucket' => $run->status->statusBucket()
->value,
                'closed_reason' => $summary?->closed_reason,
                'compatibility' => $run->compatibility,
                'connection' => $run->connection,
                'queue' => $run->queue,
                'run_timeout_seconds' => $run->run_timeout_seconds !== null
                    ? (int) $run->run_timeout_seconds
                    : null,
                'execution_deadline_at' => $run->execution_deadline_at?->toIso8601String(),
                'run_deadline_at' => $run->run_deadline_at?->toIso8601String(),
                ...($timeoutCleanup === null ? [] : [
                    'timeout_cleanup' => $timeoutCleanup,
                ]),
                'started_at' => $run->started_at?->toIso8601String(),
                'closed_at' => $run->closed_at?->toIso8601String(),
                'last_progress_at' => $run->last_progress_at?->toIso8601String(),
                'wait_kind' => $summary?->wait_kind,
                'wait_reason' => $summary?->wait_reason,
            ],
            'run_count' => (int) $instance->run_count,
            'actions' => [
                'can_signal' => $isCurrentRun && $isOpen && ! $protected,
                'can_query' => $classResolvable && $isOpen && ! $protected,
                'can_update' => $isCurrentRun && $isOpen && $classResolvable && ! $protected,
                'can_cancel' => $isCurrentRun && $isOpen,
                'can_terminate' => $isCurrentRun && $isOpen,
                'can_repair' => $isCurrentRun && $isOpen,
                'can_archive' => $run->status->isTerminal() && $run->archived_at === null,
                'can_redrive' => $redriveBlockedReason === null,
                'redrive_blocked_reason' => $redriveBlockedReason,
            ],
            'reason' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deliverSignal(
        string $instanceId,
        string $name,
        array $options,
        bool $runtimeReserved,
    ): array {
        $payloadCodec = is_string($options['payload_codec'] ?? null)
            ? CodecRegistry::canonicalize($options['payload_codec'])
            : null;
        $payloadBlob = $options['payload_blob'] ?? null;
        $loaded = $this->loadControlPlaneWorkflow($instanceId, $options);
        $stub = $loaded['workflow'] ?? null;
        $error = $loaded['error'] ?? null;

        if ($error !== null || ! $stub instanceof WorkflowStub) {
            return $error ?? $this->notFoundControlPlaneResult($instanceId, 'workflow_command_id');
        }

        $arguments = $this->commandArguments($options);
        try {
            $stub = $this->withRequestIdOption($stub->withCommandContext($this->commandContext($options)), $options);
            $result = $runtimeReserved
                ? $stub->attemptRuntimeSignalWithArguments($name, $arguments, $payloadCodec, $payloadBlob)
                : $stub->attemptSignalWithArguments(
                    $name,
                    $arguments,
                    $payloadCodec,
                    $payloadBlob,
                    supportsProtection: false,
                );
        } catch (InvalidCommandRequestIdException $exception) {
            return $this->invalidRequestIdResult($instanceId, $exception);
        } catch (PayloadProtectionException $exception) {
            return [
                'accepted' => false,
                'workflow_instance_id' => $instanceId,
                'workflow_id' => $instanceId,
                'workflow_command_id' => null,
                'signal_name' => $name,
                'reason' => $exception->getMessage(),
                'status' => 409,
            ];
        }

        return array_merge(
            CommandResponse::payload($result),
            [
                'accepted' => $result->accepted(),
                'workflow_instance_id' => $instanceId,
                'workflow_command_id' => $result->requestIdConflict() ? null : $result->commandId(),
                'signal_name' => $name,
                'command_reason' => $result->reason(),
                'reason' => $result->rejected() ? $result->rejectionReason() : null,
                'status' => $this->signalStatus($result),
            ],
        );
    }

    private function tryResolveWorkflowClass(string $workflowType): ?string
    {
        try {
            return TypeRegistry::resolveWorkflowClass($workflowType, $workflowType);
        } catch (LogicException) {
            return null;
        }
    }

    private function resolveOrCreateInstance(
        string $workflowType,
        string $workflowClass,
        ?string $instanceId,
        ?string $namespace = null,
    ): WorkflowInstance {
        if ($instanceId === null) {
            /** @var WorkflowInstance $instance */
            $instance = $this->instanceQuery()
                ->create([
                    'workflow_class' => $workflowClass,
                    'workflow_type' => $workflowType,
                    'namespace' => $namespace,
                    'reserved_at' => now(),
                    'run_count' => 0,
                ]);

            return $instance->fresh();
        }

        WorkflowInstanceId::assertValid($instanceId);

        $now = now();

        $this->instanceQuery()
            ->insertOrIgnore([
                'id' => $instanceId,
                'workflow_class' => $workflowClass,
                'workflow_type' => $workflowType,
                'namespace' => $namespace,
                'reserved_at' => $now,
                'run_count' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

        /** @var WorkflowInstance $instance */
        $instance = $this->instanceQuery()
            ->with('currentRun')
            ->lockForUpdate()
            ->findOrFail($instanceId);

        \Workflow\V2\StateMachine\Binding\ChildReservationStore::assertOrdinaryStartAllowed($instance);

        if ($instance->namespace !== $namespace) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] cannot be reused with a different namespace.',
                $instanceId,
            ));
        }

        if ($instance->workflow_type !== $workflowType) {
            throw new LogicException(sprintf(
                'Workflow instance [%s] is reserved for durable type [%s] and cannot be reused for [%s].',
                $instanceId,
                $instance->workflow_type,
                $workflowType,
            ));
        }

        if ($instance->workflow_class !== $workflowClass) {
            $instance->forceFill([
                'workflow_class' => $workflowClass,
            ])->save();
        }

        return $instance;
    }

    private function classPropertyDefault(string $workflowClass, string $property): ?string
    {
        $defaults = DefaultPropertyCache::for($workflowClass);

        return isset($defaults[$property]) && is_string($defaults[$property]) && $defaults[$property] !== ''
            ? $defaults[$property]
            : null;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function commandAttributes(CommandContext $commandContext, array $attributes): array
    {
        return array_merge($commandContext->attributes(), $attributes);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{
     *     workflow: WorkflowStub|null,
     *     error: array<string, mixed>|null,
     * }
     */
    private function loadControlPlaneWorkflow(string $instanceId, array $options): array
    {
        $namespace = $this->namespaceOption($options);
        $runId = $options['run_id'] ?? null;

        try {
            $query = $this->instanceQuery();

            if ($namespace !== null) {
                $query->where('namespace', $namespace);
            }

            /** @var WorkflowInstance $instance */
            $instance = $query->findOrFail($instanceId);
            $workflow = WorkflowStub::loadSelection($instanceId, is_string($runId) ? $runId : null, $namespace);
        } catch (ModelNotFoundException) {
            return [
                'workflow' => null,
                'error' => null,
            ];
        }

        if (($options['strict_configured_type_validation'] ?? false) === true) {
            $run = CurrentRunResolver::forInstance($instance);

            if ($run instanceof WorkflowRun) {
                $message = is_string($run->workflow_type)
                    ? $this->configuredWorkflowValidationMessage($run->workflow_type)
                    : null;

                if ($message !== null) {
                    return [
                        'workflow' => null,
                        'error' => [
                            'workflow_instance_id' => $instanceId,
                            'workflow_id' => $instanceId,
                            'run_id' => $run->id,
                            'workflow_type' => $run->workflow_type,
                            'blocked_reason' => 'configured_workflow_type_invalid',
                            'reason' => 'configured_workflow_type_invalid',
                            'message' => $message,
                            'status' => 409,
                        ],
                    ];
                }
            }
        }

        return [
            'workflow' => $workflow,
            'error' => null,
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @return array<int|string, mixed>
     */
    private function commandArguments(array $options): array
    {
        $arguments = $options['arguments'] ?? [];

        return is_array($arguments) ? $arguments : [];
    }

    /**
     * An explicit request_id option is the caller's command key and takes
     * precedence over any key already carried by the command context.
     * Null clears an inherited key; empty or invalid values are refused.
     *
     * @param array<string, mixed> $options
     */
    private function withRequestIdOption(WorkflowStub $stub, array $options): WorkflowStub
    {
        if (! array_key_exists('request_id', $options)) {
            return $stub;
        }

        return $stub->withRequestId(CommandRequestIdentity::validate($options['request_id']));
    }

    /**
     * @return array<string, mixed>
     */
    private function invalidRequestIdResult(string $instanceId, InvalidCommandRequestIdException $exception): array
    {
        return [
            'success' => false,
            'accepted' => false,
            'recorded' => false,
            'workflow_instance_id' => $instanceId,
            'workflow_id' => $instanceId,
            'workflow_command_id' => null,
            'command_id' => null,
            'update_id' => null,
            'reason' => $exception->reason(),
            ...($exception->outcome() === null ? [] : [
                'outcome' => $exception->outcome(),
            ]),
            'message' => $exception->getMessage(),
            'validation_errors' => $exception->validationErrors(),
            'status' => 422,
        ];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function commandContext(array $options): CommandContext
    {
        $commandContext = ($options['command_context'] ?? null) instanceof CommandContext
            ? $options['command_context']
            : CommandContext::controlPlane();
        $serviceCallIdentity = ServiceCallEffectIdentity::fromOptions($options);

        return ! $serviceCallIdentity instanceof ServiceCallEffectIdentity
            ? $commandContext
            : $commandContext->with([
                'service_call' => $serviceCallIdentity->commandContext(),
            ]);
    }

    private function configuredWorkflowValidationMessage(string $workflowType): ?string
    {
        if (class_exists($workflowType) && is_subclass_of($workflowType, \Workflow\V2\Workflow::class)) {
            return null;
        }

        $configured = config('workflows.v2.types.workflows', []);

        if (! is_array($configured) || ! array_key_exists($workflowType, $configured)) {
            return null;
        }

        $workflowClass = $configured[$workflowType];

        if (! is_string($workflowClass) || ! class_exists($workflowClass) || ! is_subclass_of(
            $workflowClass,
            \Workflow\V2\Workflow::class
        )) {
            return sprintf(
                'Configured durable workflow type [%s] points to [%s], which is not a loadable workflow class.',
                $workflowType,
                is_scalar($workflowClass) ? (string) $workflowClass : get_debug_type($workflowClass),
            );
        }

        return null;
    }

    private function resolveNamespace(array $options): ?string
    {
        $namespace = $options['namespace'] ?? config('workflows.v2.namespace');

        return is_string($namespace) && trim($namespace) !== ''
            ? trim($namespace)
            : null;
    }

    private function namespaceOption(array $options): ?string
    {
        $namespace = $options['namespace'] ?? null;

        return is_string($namespace) && trim($namespace) !== ''
            ? trim($namespace)
            : null;
    }

    private function notFoundControlPlaneResult(string $instanceId, string $idField): array
    {
        return [
            'accepted' => false,
            'workflow_instance_id' => $instanceId,
            'workflow_id' => $instanceId,
            $idField => null,
            'reason' => 'instance_not_found',
            'status' => 404,
        ];
    }

    private function signalStatus(\Workflow\V2\CommandResult $result): int
    {
        return match ($result->outcome()) {
            CommandOutcome::RejectedUnknownSignal->value => 404,
            CommandOutcome::RejectedInvalidArguments->value => 422,
            default => $result->accepted() ? 202 : 409,
        };
    }

    private function updateStatus(UpdateResult $result): int
    {
        return match (true) {
            $result->outcome() === CommandOutcome::RejectedUnknownUpdate
->value => 404,
            $result->outcome() === CommandOutcome::RejectedInvalidArguments
->value => 422,
            $result->rejected() => 409,
            $result->failed() => 422,
            $result->updateStatus() === 'accepted' => 202,
            default => 200,
        };
    }

    private function instanceQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return ConfiguredV2Models::query('instance_model', WorkflowInstance::class);
    }

    private function runQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return ConfiguredV2Models::query('run_model', WorkflowRun::class);
    }

    private function taskQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return ConfiguredV2Models::query('task_model', WorkflowTask::class);
    }

    private static function storageTransactionAttempts(): int
    {
        return max(1, (int) config('workflows.storage.transaction_attempts', 5));
    }

    private function projectRun(WorkflowRun $run): void
    {
        $this->historyProjectionRole()
            ->projectRun($run);
    }

    private function historyProjectionRole(): HistoryProjectionRole
    {
        /** @var HistoryProjectionRole $role */
        $role = app(HistoryProjectionRole::class);

        return $role;
    }

    /**
     * @param array<string, mixed>|null $memo
     * @param array<string, scalar|list<string>|null>|null $searchAttributes
     * @param array<string, string> $searchAttributeTypes
     */
    private function seedTypedVisibilityMetadata(
        WorkflowRun $run,
        ?array $memo,
        ?array $searchAttributes,
        array $searchAttributeTypes = [],
    ): void {
        // Start gets the memo and search attribute limits upserts get (#853).
        StructuralLimits::guardStartMetadata($memo, $searchAttributes);

        if (is_array($memo) && $memo !== []) {
            app(MemoUpsertService::class)->upsert($run, new UpsertMemosCall($memo), 0);
            $run->unsetRelation('memos');
        }

        if (is_array($searchAttributes) && $searchAttributes !== []) {
            app(SearchAttributeUpsertService::class)->upsert(
                $run,
                new UpsertSearchAttributesCall($searchAttributes),
                0,
                attributeTypes: $searchAttributeTypes,
            );
            $run->unsetRelation('searchAttributes');
        }
    }

    /**
     * @return array<string, string>
     */
    private static function normalizeSearchAttributeTypes(mixed $types): array
    {
        if (! is_array($types)) {
            return [];
        }

        $normalized = [];

        foreach ($types as $key => $type) {
            if (! is_string($key) || ! is_string($type)) {
                continue;
            }

            if (! in_array($type, WorkflowSearchAttribute::VALID_TYPES, true)) {
                continue;
            }

            $normalized[$key] = $type;
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * @param array<string, mixed>|null $values
     *
     * @return array<string, mixed>|null
     */
    private static function visibilityMetadataPayload(?array $values): ?array
    {
        return is_array($values) && $values !== [] ? $values : null;
    }

    /**
     * Resolve the start-time pinning marker the caller wants stamped on
     * the run. Operators (or the server's start-time router) pass the
     * marker as `build_id` or `compatibility`; either name is honored
     * so SDKs can pick whichever feels natural without bespoke logic.
     *
     * @param array<string, mixed> $options
     */
    private static function normalizeCompatibilityOption(array $options): ?string
    {
        foreach (['build_id', 'compatibility'] as $key) {
            $value = $options[$key] ?? null;

            if (! is_string($value)) {
                continue;
            }

            $value = trim($value);

            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }
}
