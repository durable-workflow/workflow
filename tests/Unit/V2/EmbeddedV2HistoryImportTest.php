<?php

declare(strict_types=1);

namespace Tests\Unit\V2;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use Workflow\Serializers\CodecRegistry;
use Workflow\Serializers\Serializer;
use Workflow\V2\Enums\ActivityAttemptStatus;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Enums\TimerStatus;
use Workflow\V2\Jobs\RunTimerTask;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowFailure;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowInstance;
use Workflow\V2\Models\WorkflowMemo;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowRunSummary;
use Workflow\V2\Models\WorkflowSearchAttribute;
use Workflow\V2\Models\WorkflowSignal;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Models\WorkflowTimer;
use Workflow\V2\Models\WorkflowUpdate;
use Workflow\V2\Support\ActivityOutcomeRecorder;
use Workflow\V2\Support\ActivityTaskClaimer;
use Workflow\V2\Support\CurrentRunResolver;
use Workflow\V2\Support\DefaultWorkflowTaskBridge;
use Workflow\V2\Support\EmbeddedV2HistoryImport;
use Workflow\V2\Support\EmbeddedV2ImportContract;
use Workflow\V2\Support\ExternalPayloadReference;
use Workflow\V2\Support\ExternalPayloads;
use Workflow\V2\Support\HistoryExport;
use Workflow\V2\Support\MemoPayload;
use Workflow\V2\Support\PendingUpdateCloser;
use Workflow\V2\Support\RunDetailView;
use Workflow\V2\Support\RunListItemView;
use Workflow\V2\Support\RunSignalView;
use Workflow\V2\Support\RunSummaryProjectionDrift;
use Workflow\V2\Support\RunSummaryProjector;
use Workflow\V2\Support\RunUpdateView;
use Workflow\V2\Support\TaskRepair;
use Workflow\V2\Support\TimerRecovery;

final class EmbeddedV2HistoryImportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // These fixtures run one app across several namespaces (#889).
        config()
            ->set('workflows.v2.all_namespaces', true);
    }

    #[DataProvider('invalidMessageCommands')]
    public function testImportRejectsMessageCommandReferencesOutsideItsBundle(
        string $kind,
        string $case,
        bool $dryRun
    ): void {
        [$bundle, $messageId] = $this->messageBundle($kind);
        $this->clearWorkflowState();
        $command = null;
        $foreignBefore = null;
        if (in_array($case, ['foreign-namespace', 'same-namespace-other-run', 'null-namespace'], true)) {
            $namespace = match ($case) {
                'same-namespace-other-run' => 'tenant-a',
                'null-namespace' => null,
                default => 'tenant-b',
            };
            $command = $this->otherMessageCommand($kind, $namespace);
            $foreignBefore = $command->fresh()
                ->getAttributes();
            $bundle[$kind === 'signal' ? 'signals' : 'updates'][0]['command_id'] = $command->id;
        } elseif ($case === 'missing-command') {
            $bundle['commands'] = [];
        } elseif ($case === 'wrong-kind') {
            $bundle['commands'][0]['type'] = $kind === 'signal' ? 'update' : 'signal';
        } elseif ($case === 'invalid-command-status') {
            $bundle['commands'][0]['status'] = 'unknown';
        } elseif ($case === 'padded-command-kind') {
            $bundle['commands'][0]['type'] = ' ' . $kind . ' ';
        } elseif ($case === 'padded-reference') {
            $bundle[$kind === 'signal' ? 'signals' : 'updates'][0]['command_id'] = ' ' . $bundle['commands'][0]['id'] . ' ';
        } else {
            unset($bundle[$kind === 'signal' ? 'signals' : 'updates'][0]['command_id']);
        }
        $bundle = $this->resealBundle($bundle);
        $before = $this->workflowStateSnapshot();

        $report = EmbeddedV2HistoryImport::import($bundle, [
            'dry_run' => $dryRun,
        ]);
        if (! $dryRun && $report['status'] === 'imported' && $command instanceof WorkflowCommand) {
            // The counterfactual must reach ordinary worker application, where
            // an unowned command ID used to change another run's command.
            $this->applyImportedMessage($bundle, $kind, $messageId);
        }

        if ($command instanceof WorkflowCommand) {
            $this->assertSame($foreignBefore, $command->fresh()->getAttributes());
        }
        $this->assertSame('rejected', $report['status']);
        $this->assertContains(
            'references.message_command_invalid',
            array_column($report['eligibility']['errors'], 'rule')
        );
        $this->assertSame(0, array_sum($report['rows']));
        $this->assertSame($before, $this->workflowStateSnapshot());
    }

    public static function invalidMessageCommands(): iterable
    {
        foreach (['signal', 'update'] as $kind) {
            foreach (['foreign-namespace', 'same-namespace-other-run', 'null-namespace', 'missing-command',
                'wrong-kind', 'invalid-command-status', 'missing-command-id', 'padded-command-kind', 'padded-reference'] as $case) {
                foreach ([false, true] as $dryRun) {
                    yield $kind . '/' . $case . ($dryRun ? '/preview' : '/write') => [$kind, $case, $dryRun];
                }
            }
        }
    }

    #[DataProvider('messageKinds')]
    public function testOwnedImportedMessageCommandsStillApplyOnTheImportedRun(string $kind): void
    {
        [$bundle, $messageId] = $this->messageBundle($kind);
        $this->clearWorkflowState();
        $other = $this->otherMessageCommand($kind, 'tenant-b');
        $before = $other->fresh()
            ->getAttributes();

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertSame('imported', $report['status'], json_encode($report, JSON_THROW_ON_ERROR));
        $this->applyImportedMessage($bundle, $kind, $messageId);
        $command = WorkflowCommand::query()->findOrFail($bundle['commands'][0]['id']);
        $this->assertSame($bundle['workflow']['run_id'], $command->workflow_run_id);
        $this->assertSame($bundle['workflow']['instance_id'], $command->workflow_instance_id);
        $this->assertNotNull($command->applied_at);
        $this->assertSame($before, $other->fresh()->getAttributes());
        $this->assertSame('already_imported', EmbeddedV2HistoryImport::import($bundle)['status']);
    }

    public static function messageKinds(): iterable
    {
        yield 'signal' => ['signal'];
        yield 'update' => ['update'];
    }

    #[DataProvider('unownedCopiedReferences')]
    public function testImportRejectsEveryUnownedCopiedReference(
        string $case,
        string $expectedRule,
        bool $dryRun,
    ): void {
        $bundle = str_starts_with($case, 'signal-')
            ? $this->messageBundle('signal')[0]
            : (str_starts_with($case, 'update-') ? $this->messageBundle(
                'update'
            )[0] : $this->runningBundleWithOpenWork());
        $reference = (string) Str::ulid();
        $foreignFailure = null;
        $foreignHistoryCommand = null;

        if ($case === 'command-resolved-run' || $case === 'command-requested-run') {
            $bundle['commands'][] = [
                'id' => (string) Str::ulid(),
                'type' => 'start',
                'status' => 'accepted',
                'sequence' => 99,
                'accepted_at' => now()
                    ->toJSON(),
                $case === 'command-resolved-run' ? 'resolved_run_id' : 'requested_run_id' => $reference,
            ];
        } elseif ($case === 'signal-resolved-run') {
            $bundle['signals'][0]['resolved_run_id'] = $reference;
        } elseif ($case === 'update-resolved-run') {
            $bundle['updates'][0]['resolved_run_id'] = $reference;
        } elseif ($case === 'archive-command') {
            $bundle['workflow']['archive_command_id'] = $reference;
        } elseif ($case === 'history-task') {
            $bundle['history_events'][0]['workflow_task_id'] = $reference;
        } elseif ($case === 'history-command') {
            $bundle['history_events'][0]['workflow_command_id'] = $reference;
        } elseif ($case === 'activity-current-attempt') {
            $bundle['activities'][0]['current_attempt_id'] = $reference;
        } elseif ($case === 'activity-attempt-task') {
            $bundle['activities'][0]['attempts'][] = [
                'id' => (string) Str::ulid(),
                'status' => 'completed',
                'workflow_task_id' => $reference,
                'attempt_number' => 1,
                'started_at' => now()
                    ->toJSON(),
            ];
        } elseif ($case === 'attempt-without-activity') {
            $bundle['activities'][0]['status'] = 'unsupported';
            $bundle['activities'][0]['attempts'][] = [
                'id' => (string) Str::ulid(),
                'status' => 'completed',
                'attempt_number' => 1,
                'started_at' => now()
                    ->toJSON(),
            ];
        } elseif (str_starts_with($case, 'task-')) {
            $field = substr($case, strlen('task-'));
            if ($field === 'resume-activity') {
                $bundle['tasks'][0]['payload']['resume_source_kind'] = 'activity_execution';
                $bundle['tasks'][0]['payload']['resume_source_id'] = $reference;
            } else {
                $bundle['tasks'][0]['payload'][$field] = $reference;
            }
        } elseif ($case === 'failure-activity') {
            $bundle['failures'][] = [
                'id' => (string) Str::ulid(),
                'source_kind' => 'activity_execution',
                'source_id' => $reference,
            ];
        } elseif ($case === 'update-failure' || $case === 'update-missing-failure') {
            $foreignFailure = $case === 'update-failure' ? $reference : null;
            $bundle['updates'][0]['failure_id'] = $reference;
        } elseif ($case === 'moved-history-command') {
            $foreignHistoryCommand = $reference;
            $bundle['history_events'][] = $this->movedMessageHistoryEvent(
                $bundle,
                'signal',
                $foreignHistoryCommand,
            );
        }

        $bundle = $this->resealBundle($bundle);
        $this->clearWorkflowState();
        if ($foreignFailure !== null) {
            $command = $this->otherMessageCommand('update', 'tenant-b');
            WorkflowFailure::query()->create([
                'id' => $foreignFailure,
                'workflow_run_id' => $command->workflow_run_id,
                'source_kind' => 'workflow',
                'source_id' => $command->workflow_run_id,
                'propagation_kind' => 'local',
                'exception_class' => 'ForeignFailure',
                'message' => 'foreign',
                'file' => '',
            ]);
        }
        if ($foreignHistoryCommand !== null) {
            $this->otherMessageCommand('signal', 'tenant-b', $foreignHistoryCommand);
        }
        $before = $this->workflowStateSnapshot();

        $report = EmbeddedV2HistoryImport::import($bundle, [
            'dry_run' => $dryRun,
        ]);

        $this->assertSame('rejected', $report['status']);
        $this->assertContains($expectedRule, array_column($report['eligibility']['errors'], 'rule'));
        $this->assertSame(0, array_sum($report['rows']));
        $this->assertSame($before, $this->workflowStateSnapshot());
    }

    public static function unownedCopiedReferences(): iterable
    {
        $cases = [
            'command-resolved-run' => 'references.resolved_run_invalid',
            'command-requested-run' => 'references.requested_run_invalid',
            'signal-resolved-run' => 'references.resolved_run_invalid',
            'update-resolved-run' => 'references.resolved_run_invalid',
            'archive-command' => 'references.archive_command_invalid',
            'history-task' => 'references.history_task_invalid',
            'history-command' => 'references.history_command_invalid',
            'activity-current-attempt' => 'references.activity_current_attempt_invalid',
            'activity-attempt-task' => 'references.activity_attempt_task_invalid',
            'attempt-without-activity' => 'references.activity_attempt_without_activity',
            'task-activity_execution_id' => 'references.task_payload_invalid',
            'task-activity_attempt_id' => 'references.task_payload_invalid',
            'task-timer_id' => 'references.task_payload_invalid',
            'task-workflow_signal_id' => 'references.task_payload_invalid',
            'task-workflow_update_id' => 'references.task_payload_invalid',
            'task-workflow_command_id' => 'references.task_payload_invalid',
            'task-resume-activity' => 'references.task_payload_invalid',
            'failure-activity' => 'references.failure_activity_invalid',
            'update-failure' => 'references.update_failure_invalid',
            'update-missing-failure' => 'references.update_failure_invalid',
            'moved-history-command' => 'references.history_command_invalid',
        ];
        foreach ($cases as $case => $rule) {
            foreach ([false, true] as $dryRun) {
                yield $case . ($dryRun ? '/preview' : '/write') => [$case, $rule, $dryRun];
            }
        }
    }

    public function testImportedUpdateFailureRemainsOwnedAndIdempotent(): void
    {
        [$bundle] = $this->messageBundle('update');
        $failureId = (string) Str::ulid();
        $bundle['updates'][0]['failure_id'] = $failureId;
        $bundle['failures'][] = [
            'id' => $failureId,
            'source_kind' => 'workflow',
            'source_id' => $bundle['workflow']['run_id'],
            'message' => 'Imported update failure',
        ];
        $bundle = $this->resealBundle($bundle);
        $this->clearWorkflowState();

        $first = EmbeddedV2HistoryImport::import($bundle);
        $this->assertSame('imported', $first['status'], json_encode($first, JSON_THROW_ON_ERROR));
        $update = WorkflowUpdate::query()->findOrFail($bundle['updates'][0]['id']);
        $this->assertSame($failureId, $update->failure?->id);
        $this->assertSame($update->workflow_run_id, $update->failure?->workflow_run_id);
        $before = $this->workflowStateSnapshot();
        foreach ([true, false] as $dryRun) {
            $retry = EmbeddedV2HistoryImport::import($bundle, [
                'dry_run' => $dryRun,
            ]);
            $this->assertSame('already_imported', $retry['status'], json_encode($retry, JSON_THROW_ON_ERROR));
            $this->assertSame(0, array_sum($retry['rows']));
            $this->assertSame($before, $this->workflowStateSnapshot());
        }
    }

    #[DataProvider('legacyImportedMessageReferences')]
    public function testLegacyImportedMessageViewsCannotResolveAnotherWorkflowsRows(
        string $reference,
        ?string $namespace
    ): void {
        $kind = $reference === 'signal-command' ? 'signal' : 'update';
        [$bundle, $messageId] = $this->messageBundle($kind);
        $this->clearWorkflowState();
        $this->assertSame('imported', EmbeddedV2HistoryImport::import($bundle)['status']);
        $foreign = $this->otherMessageCommand($kind, $namespace);
        $marker = 'foreign-message-' . Str::ulid();
        $foreign->forceFill([
            'source' => $marker,
        ])->save();
        if ($reference === 'update-failure') {
            $failure = WorkflowFailure::query()->create([
                'workflow_run_id' => $foreign->workflow_run_id,
                'source_kind' => 'workflow',
                'source_id' => $foreign->workflow_run_id,
                'propagation_kind' => 'local',
                'exception_class' => 'ForeignFailure',
                'message' => $marker,
                'file' => '',
            ]);
            WorkflowUpdate::query()->findOrFail($messageId)->forceFill([
                'failure_id' => $failure->id,
            ])->save();
        } else {
            $model = $kind === 'signal' ? WorkflowSignal::class : WorkflowUpdate::class;
            $model::query()->findOrFail($messageId)->forceFill([
                'workflow_command_id' => $foreign->id,
            ])->save();
        }
        $before = $this->workflowStateSnapshot();
        $run = WorkflowRun::query()->findOrFail($bundle['workflow']['run_id']);
        $view = $kind === 'signal' ? RunSignalView::forRun($run) : RunUpdateView::forRun($run);

        $this->assertStringNotContainsString($marker, json_encode($view, JSON_THROW_ON_ERROR));
        $this->assertSame($before, $this->workflowStateSnapshot());
    }

    public static function legacyImportedMessageReferences(): iterable
    {
        foreach (['signal-command', 'update-command', 'update-failure'] as $reference) {
            foreach (['tenant-a', 'tenant-b', null] as $namespace) {
                yield $reference . '/' . ($namespace ?? 'null') => [$reference, $namespace];
            }
        }
    }

    #[DataProvider('sharedInstanceMessageCommands')]
    public function testLegacySharedInstanceMessagesKeepNamespaceOwnership(string $kind, ?string $namespace): void
    {
        [$run, $command, $marker] = $this->sharedInstanceMessage($kind, $namespace);
        $before = $this->workflowStateSnapshot();
        $view = $kind === 'signal' ? RunSignalView::forRun($run) : RunUpdateView::forRun($run);

        if ($namespace === $run->namespace) {
            $this->assertStringContainsString($marker, json_encode($view, JSON_THROW_ON_ERROR));
        } else {
            $this->assertStringNotContainsString($marker, json_encode($view, JSON_THROW_ON_ERROR));
        }
        $this->assertSame($before, $this->workflowStateSnapshot());
    }

    public static function sharedInstanceMessageCommands(): iterable
    {
        foreach (['signal', 'update'] as $kind) {
            foreach (['tenant-a', 'tenant-b', 'TENANT-A', null] as $namespace) {
                yield $kind . '/' . ($namespace ?? 'null') => [$kind, $namespace];
            }
        }
    }

    #[DataProvider('sharedInstanceNamespaces')]
    public function testLegacySharedInstanceCurrentRunAndDetailsStayInTheirNamespace(?string $namespace): void
    {
        [$run, $command, $marker] = $this->sharedInstanceMessage('signal', $namespace);
        $instance = WorkflowInstance::query()->findOrFail($command->workflow_instance_id);
        $instance->forceFill([
            'business_key' => $marker,
            'visibility_labels' => [
                'fixture' => $marker,
            ],
            'current_run_id' => $command->workflow_run_id,
        ])->save();
        $run->summary?->forceFill([
            'business_key' => $marker,
            'visibility_labels' => [
                'fixture' => $marker,
            ],
        ])->save();
        $before = $this->workflowStateSnapshot();
        $current = CurrentRunResolver::forRun($run);
        $instanceCurrent = CurrentRunResolver::forInstance($instance);
        $detail = RunDetailView::forRun($run);

        if ($namespace === $run->namespace) {
            $this->assertSame($run->id, $current?->id);
            $this->assertSame($run->id, $instanceCurrent?->id);
            $this->assertContains($command->workflow_run_id, array_column($detail['run_navigation'], 'run_id'));
            $this->assertSame($marker, $detail['business_key']);
        } else {
            $this->assertNull($current);
            $this->assertSame($command->workflow_run_id, $instanceCurrent?->id);
            $this->assertSame([], $detail['run_navigation']);
            $this->assertNull($detail['current_run_id']);
            $this->assertNull($detail['business_key']);
            $this->assertSame([], $detail['visibility_labels']);
            $foreignDetail = RunDetailView::forRun($command->run->fresh());
            $this->assertNotContains($run->id, array_column($foreignDetail['run_navigation'], 'run_id'));
        }
        $this->assertSame($before, $this->workflowStateSnapshot());
    }

    public static function sharedInstanceNamespaces(): iterable
    {
        foreach (['tenant-a', 'tenant-b', 'TENANT-A', null] as $namespace) {
            yield $namespace ?? 'null' => [$namespace];
        }
    }

    #[DataProvider('sharedInstanceProjectionPaths')]
    public function testLegacySharedInstanceProjectionMetadataKeepsNamespaceOwnership(
        string $path,
        ?string $namespace,
    ): void {
        [$run, $command, $marker] = $this->sharedInstanceMessage('signal', $namespace);
        $instance = WorkflowInstance::query()->findOrFail($command->workflow_instance_id);
        $instance->forceFill([
            'business_key' => $marker,
            'visibility_labels' => [
                'fixture' => $marker,
            ],
            'current_run_id' => $run->id,
        ])->save();
        $summary = $run->summary;
        $this->assertInstanceOf(WorkflowRunSummary::class, $summary);
        $summary->forceFill([
            'workflow_instance_id' => $run->workflow_instance_id,
            'business_key' => $marker,
            'visibility_labels' => [
                'fixture' => $marker,
            ],
            'is_current_run' => true,
            'projection_schema_version' => 2,
        ])->save();
        $instanceBefore = $instance->fresh()
            ->getRawOriginal();
        $before = $this->workflowStateSnapshot();

        $view = match ($path) {
            'projection' => RunSummaryProjector::project($run->fresh())->toArray(),
            'claim' => $this->claimedRunSummary($run),
            'list' => RunListItemView::fromSummary($summary->fresh()),
            'export' => HistoryExport::forRun($run->fresh()),
        };

        if ($namespace === $run->namespace) {
            $this->assertStringContainsString($marker, json_encode($view, JSON_THROW_ON_ERROR));
        } else {
            $this->assertStringNotContainsString($marker, json_encode($view, JSON_THROW_ON_ERROR));
        }
        $this->assertSame($instanceBefore, $instance->fresh()->getRawOriginal());
        if (in_array($path, ['list', 'export'], true)) {
            $this->assertSame($before, $this->workflowStateSnapshot());
        }
    }

    public static function sharedInstanceProjectionPaths(): iterable
    {
        foreach (['projection', 'claim', 'list', 'export'] as $path) {
            foreach (['tenant-a', 'tenant-b', 'TENANT-A', null] as $namespace) {
                yield $path . '/' . ($namespace ?? 'null') => [$path, $namespace];
            }
        }
    }

    #[DataProvider('sharedInstanceNamespaces')]
    public function testLegacySharedInstanceProjectionRepairDoesNotRemainStale(?string $namespace): void
    {
        [$run, $command] = $this->sharedInstanceMessage('signal', $namespace);
        $instance = WorkflowInstance::query()->findOrFail($command->workflow_instance_id);
        $instance->forceFill([
            'current_run_id' => $run->id,
        ])->save();
        $before = $instance->fresh()
            ->getRawOriginal();

        RunSummaryProjector::project($run->fresh());

        $this->assertSame(0, RunSummaryProjectionDrift::staleSummaryQuery(runIds: [$run->id])->count());
        $this->assertSame($before, $instance->fresh()->getRawOriginal());
    }

    #[DataProvider('sharedInstanceNamespaces')]
    public function testCurrentRunPointerCannotAdoptAnotherNamespace(?string $namespace): void
    {
        [$run, $command] = $this->sharedInstanceMessage('signal', $namespace);
        $instance = WorkflowInstance::query()->findOrFail($command->workflow_instance_id);
        $before = $this->workflowStateSnapshot();
        if ($namespace === $run->namespace) {
            CurrentRunResolver::syncPointer($instance, $run);
            $this->assertSame($run->id, $instance->fresh()->current_run_id);
        } else {
            try {
                CurrentRunResolver::syncPointer($instance, $run);
                $this->fail('A foreign-namespace run must not become the current instance run.');
            } catch (\LogicException $error) {
                $this->assertSame('workflow_instance_current_run_mismatch', $error->getMessage());
            }
            $this->assertSame($before, $this->workflowStateSnapshot());
        }
    }

    #[DataProvider('legacyImportedMessageEffects')]
    public function testLegacyImportedMessageEffectsCannotUseAnotherWorkflowsCommand(
        string $effect,
        ?string $namespace
    ): void {
        $kind = $effect === 'signal' ? 'signal' : 'update';
        [$bundle, $messageId] = $this->messageBundle($kind);
        $this->clearWorkflowState();
        $this->assertSame('imported', EmbeddedV2HistoryImport::import($bundle)['status']);
        $foreign = $this->otherMessageCommand($kind, $namespace);
        $marker = 'foreign-command-' . Str::ulid();
        $foreign->forceFill([
            'source' => $marker,
        ])->save();
        $model = $kind === 'signal' ? WorkflowSignal::class : WorkflowUpdate::class;
        $model::query()->findOrFail($messageId)->forceFill([
            'workflow_command_id' => $foreign->id,
        ])->save();
        $foreignBefore = $foreign->fresh()
            ->getRawOriginal();
        $run = WorkflowRun::query()->findOrFail($bundle['workflow']['run_id']);
        if ($effect === 'terminal-update') {
            $run->forceFill([
                'status' => RunStatus::Completed,
                'closed_at' => now(),
            ])->save();
            PendingUpdateCloser::closeForTerminalRun($run);
        } elseif ($effect === 'fail-update') {
            $bridge = app(DefaultWorkflowTaskBridge::class);
            $taskId = $bundle['tasks'][0]['id'];
            $this->assertTrue($bridge->claimStatus($taskId)['claimed']);
            $result = $bridge->complete($taskId, [[
                'type' => 'fail_update',
                'update_id' => $messageId,
                'message' => 'Imported update failed',
                'exception_class' => RuntimeException::class,
                'non_retryable' => true,
            ]]);
            $this->assertTrue($result['completed'], json_encode($result, JSON_THROW_ON_ERROR));
        } else {
            $this->applyImportedMessage($bundle, $kind, $messageId);
        }

        $this->assertSame($foreignBefore, $foreign->fresh()->getRawOriginal());
        $this->assertStringNotContainsString(
            $marker,
            json_encode(HistoryExport::forRun($run->fresh()), JSON_THROW_ON_ERROR)
        );
    }

    public static function legacyImportedMessageEffects(): iterable
    {
        foreach (['signal', 'complete-update', 'fail-update', 'terminal-update'] as $effect) {
            foreach (['tenant-a', 'tenant-b', null] as $namespace) {
                yield $effect . '/' . ($namespace ?? 'null') => [$effect, $namespace];
            }
        }
    }

    #[DataProvider('legacyTimerReferences')]
    public function testImportedTimerRecoveryCannotCaptureAnotherRunsTimer(string $path, ?string $namespace): void
    {
        Queue::fake();
        $bundle = $this->runningBundleWithOpenWork();
        $this->clearWorkflowState();
        $this->assertSame('imported', EmbeddedV2HistoryImport::import($bundle, [
            'namespace' => 'tenant-a',
        ])['status']);
        $run = WorkflowRun::query()->findOrFail($bundle['workflow']['run_id']);
        $foreignCommand = $this->otherMessageCommand('signal', $namespace);
        $foreign = WorkflowTimer::query()->create([
            'workflow_run_id' => $foreignCommand->workflow_run_id,
            'sequence' => 9,
            'status' => TimerStatus::Pending,
            'delay_seconds' => 60,
            'fire_at' => now()
                ->subMinute(),
        ])->refresh();
        $before = $foreign->getRawOriginal();

        if ($path === 'restore') {
            $this->assertNull(TimerRecovery::restore($run, $foreign->id));
        } else {
            $task = $this->timerTaskForRun($run, $foreign->id);
            (new RunTimerTask($task->id))->handle();
            $this->assertSame($before, $foreign->fresh()->getRawOriginal());
            $this->assertNotNull($task->fresh()->last_claim_error);
            $this->assertSame(0, $run->historyEvents()->where('event_type', HistoryEventType::TimerFired->value)
                ->where('payload->timer_id', $foreign->id)
                ->count());
        }
        $this->assertSame($before, $foreign->fresh()->getRawOriginal());
    }

    public static function legacyTimerReferences(): iterable
    {
        foreach (['restore', 'worker'] as $path) {
            foreach (['tenant-a', 'tenant-b', null] as $namespace) {
                yield $path . '/' . ($namespace ?? 'null') => [$path, $namespace];
            }
        }
    }

    public function testImportedRunsOwnTimerStillFires(): void
    {
        Queue::fake();
        $bundle = $this->runningBundleWithOpenWork();
        $this->clearWorkflowState();
        $this->assertSame('imported', EmbeddedV2HistoryImport::import($bundle)['status']);
        $run = WorkflowRun::query()->findOrFail($bundle['workflow']['run_id']);
        $timer = $run->timers()
            ->sole();
        $timer->forceFill([
            'fire_at' => now()
                ->subMinute(),
        ])->save();
        $task = $this->timerTaskForRun($run, $timer->id);

        (new RunTimerTask($task->id))->handle();

        $this->assertSame(TimerStatus::Fired, $timer->fresh()->status);
        $this->assertSame(1, $run->historyEvents()->where('event_type', HistoryEventType::TimerFired->value)
            ->where('payload->timer_id', $timer->id)
            ->count());
    }

    public function testImportedTimerRecoveryRestoresItsOwnMissingProjection(): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $this->clearWorkflowState();
        $this->assertSame('imported', EmbeddedV2HistoryImport::import($bundle)['status']);
        $run = WorkflowRun::query()->findOrFail($bundle['workflow']['run_id']);
        $timer = $run->timers()
            ->sole();
        $this->assertSame($run->id, TimerRecovery::restore($run, $timer->id)?->workflow_run_id);
        WorkflowHistoryEvent::record($run, HistoryEventType::TimerScheduled, [
            'timer_id' => $timer->id,
            'sequence' => $timer->sequence,
            'delay_seconds' => $timer->delay_seconds,
            'fire_at' => $timer->fire_at->toJSON(),
        ]);
        $timer->delete();

        $restored = TimerRecovery::restore($run->fresh(), $timer->id);

        $this->assertInstanceOf(WorkflowTimer::class, $restored);
        $this->assertSame($run->id, $restored->workflow_run_id);
        $this->assertSame(TimerStatus::Pending, $restored->status);
        $this->assertSame($timer->sequence, $restored->sequence);
        $this->assertSame($timer->fire_at->getTimestamp(), $restored->fire_at->getTimestamp());
    }

    public function testRequestedRunMayNameAnotherRunOfTheSameWorkflowInTheTargetNamespace(): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $bundle['workflow']['namespace'] = 'tenant-a';
        $bundle['workflow']['run_number'] = 2;
        $requestedRunId = (string) Str::ulid();
        $commandId = (string) Str::ulid();
        $bundle['commands'][] = [
            'id' => $commandId,
            'type' => 'start',
            'status' => 'accepted',
            'sequence' => 99,
            'requested_run_id' => $requestedRunId,
            'resolved_run_id' => $bundle['workflow']['run_id'],
            'accepted_at' => now()
                ->toJSON(),
        ];
        $bundle = $this->resealBundle($bundle);
        $this->clearWorkflowState();
        $instance = WorkflowInstance::query()->create([
            'id' => $bundle['workflow']['instance_id'],
            'workflow_class' => $bundle['workflow']['workflow_class'],
            'workflow_type' => $bundle['workflow']['workflow_type'],
            'namespace' => $bundle['workflow']['namespace'],
            'run_count' => 1,
        ]);
        WorkflowRun::query()->create([
            'id' => $requestedRunId,
            'workflow_instance_id' => $instance->id,
            'run_number' => 1,
            'workflow_class' => $bundle['workflow']['workflow_class'],
            'workflow_type' => $bundle['workflow']['workflow_type'],
            'namespace' => $bundle['workflow']['namespace'],
            'status' => RunStatus::Completed->value,
            'payload_codec' => CodecRegistry::defaultCodec(),
        ]);

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertSame('imported', $report['status'], json_encode($report, JSON_THROW_ON_ERROR));
        $command = WorkflowCommand::query()->findOrFail($commandId);
        $this->assertSame($requestedRunId, $command->requested_workflow_run_id);
        $this->assertSame($bundle['workflow']['run_id'], $command->resolved_workflow_run_id);
    }

    #[DataProvider('messageKinds')]
    public function testRecordedInstanceMessageHandoffRemainsHistoryWhenItsCommandMoved(string $kind): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $commandId = (string) Str::ulid();
        $event = $this->movedMessageHistoryEvent($bundle, $kind, $commandId);
        $bundle['history_events'][] = $event;
        $bundle = $this->resealBundle($bundle);
        $this->clearWorkflowState();

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertSame('imported', $report['status']);
        $run = WorkflowRun::query()->findOrFail($bundle['workflow']['run_id']);
        $roundTrip = collect(HistoryExport::forRun($run)['history_events'])->firstWhere('id', $event['id']);
        $this->assertIsArray($roundTrip);
        $this->assertSame($commandId, $roundTrip['workflow_command_id']);
        $this->assertNull(WorkflowCommand::query()->find($commandId));
    }

    public function testActivityClaimRefusesAnotherRunsExecutionWithoutChangingEitherRun(): void
    {
        [$run, $foreignRun, $task, $execution, $attempt] = $this->crossRunActivityReference(TaskStatus::Ready);
        $before = [
            $run->fresh()
                ->getAttributes(),
            $foreignRun->fresh()
                ->getAttributes(),
            $task->fresh()
                ->getAttributes(),
            $execution->fresh()
                ->getAttributes(),
            $attempt->fresh()
                ->getAttributes(),
        ];

        $result = ActivityTaskClaimer::claimDetailed($task->id, 'import-worker');

        $this->assertNull($result['claim']);
        $this->assertSame('activity_execution_mismatch', $result['reason']);
        $this->assertSame($before, [
            $run->fresh()
                ->getAttributes(),
            $foreignRun->fresh()
                ->getAttributes(),
            $task->fresh()
                ->getAttributes(),
            $execution->fresh()
                ->getAttributes(),
            $attempt->fresh()
                ->getAttributes(),
        ]);
        $this->assertSame(1, ActivityAttempt::query()->count());
    }

    public function testActivityOutcomeRefusesAnotherRunsExecutionBeforeTerminalMutation(): void
    {
        [$run, $foreignRun, $task, $execution, $attempt] = $this->crossRunActivityReference(TaskStatus::Leased);
        $before = [
            $run->fresh()
                ->getAttributes(),
            $foreignRun->fresh()
                ->getAttributes(),
            $task->fresh()
                ->getAttributes(),
            $execution->fresh()
                ->getAttributes(),
            $attempt->fresh()
                ->getAttributes(),
        ];

        $result = ActivityOutcomeRecorder::record($task->id, $attempt->id, 1, 'ignored', null, 1, 0);

        $this->assertFalse($result['recorded']);
        $this->assertSame('stale_task', $result['reason']);
        $this->assertSame($before, [
            $run->fresh()
                ->getAttributes(),
            $foreignRun->fresh()
                ->getAttributes(),
            $task->fresh()
                ->getAttributes(),
            $execution->fresh()
                ->getAttributes(),
            $attempt->fresh()
                ->getAttributes(),
        ]);
    }

    #[DataProvider('legacyAttemptExecutionStatuses')]
    public function testLostLeaseRepairNeverSettlesAnotherExecutionsCurrentAttempt(ActivityStatus $status): void
    {
        [$run, $foreignRun, $task, $foreignExecution, $foreignAttempt] = $this->crossRunActivityReference(
            TaskStatus::Leased
        );
        $execution = $foreignExecution->replicate()
            ->forceFill([
                'id' => (string) Str::ulid(),
                'workflow_run_id' => $run->id,
                'status' => $status,
            ]);
        $execution->save();
        $task->forceFill([
            'payload' => [
                'activity_execution_id' => $execution->id,
            ],
            'lease_expires_at' => now()
                ->subMinute(),
        ])->save();
        $foreignBefore = [
            $foreignRun->fresh()
                ->getRawOriginal(),
            $foreignExecution->fresh()
                ->getRawOriginal(),
            $foreignAttempt->fresh()
                ->getRawOriginal(),
        ];

        $repaired = TaskRepair::recoverExistingTask($task, $run);

        $this->assertSame($foreignBefore, [
            $foreignRun->fresh()
                ->getRawOriginal(),
            $foreignExecution->fresh()
                ->getRawOriginal(),
            $foreignAttempt->fresh()
                ->getRawOriginal(),
        ]);
        if ($status === ActivityStatus::Pending) {
            $this->assertInstanceOf(WorkflowTask::class, $repaired);
            $this->assertSame(TaskStatus::Ready, $repaired->status);
        }
    }

    public static function legacyAttemptExecutionStatuses(): iterable
    {
        yield 'pending' => [ActivityStatus::Pending];
        yield 'running' => [ActivityStatus::Running];
    }

    public function testLostLeaseRepairNeverSettlesAnotherRunsExecution(): void
    {
        [$run, $foreignRun, $task, $execution, $attempt] = $this->crossRunActivityReference(TaskStatus::Leased);
        $task->forceFill([
            'lease_expires_at' => now()
                ->subMinute(),
        ])->save();
        $attempt->forceFill([
            'lease_expires_at' => now()
                ->subMinute(),
        ])->save();
        $foreignBefore = [
            $foreignRun->fresh()
                ->getAttributes(),
            $execution->fresh()
                ->getAttributes(),
            $attempt->fresh()
                ->getAttributes(),
        ];

        $recovered = TaskRepair::recoverExistingTask($task, $run);

        $this->assertInstanceOf(WorkflowTask::class, $recovered);
        $this->assertSame(TaskStatus::Ready, $recovered->status);
        $this->assertSame($foreignBefore, [
            $foreignRun->fresh()
                ->getAttributes(),
            $execution->fresh()
                ->getAttributes(),
            $attempt->fresh()
                ->getAttributes(),
        ]);
    }

    public function testHistoricalRetryMetadataRemainsImportableWithoutBecomingRowAuthority(): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $taskId = $bundle['tasks'][0]['id'];
        $bundle['tasks'][0]['payload']['retry_of_task_id'] = 'historical-task';
        $bundle['tasks'][0]['payload']['retry_after_attempt_id'] = 'historical-attempt';
        $bundle = $this->resealBundle($bundle);
        $this->clearWorkflowState();

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertSame('imported', $report['status'], json_encode($report, JSON_THROW_ON_ERROR));
        $task = WorkflowTask::query()->findOrFail($taskId);
        $this->assertSame('historical-task', $task->payload['retry_of_task_id']);
        $this->assertSame('historical-attempt', $task->payload['retry_after_attempt_id']);
    }

    #[DataProvider('namespaceConflicts')]
    public function testItNeverTreatsAnotherNamespacesRunAsAnIdempotentImport(
        ?string $target,
        ?string $existing,
        bool $dryRun
    ): void {
        $bundle = $this->runningBundleWithOpenWork();
        $bundle['workflow']['namespace'] = $target;
        $bundle = $this->resealBundle($bundle);
        $this->clearWorkflowState();
        $this->assertSame('imported', EmbeddedV2HistoryImport::import($bundle)['status']);
        WorkflowRun::query()->update([
            'namespace' => $existing,
        ]);
        WorkflowInstance::query()->update([
            'namespace' => $existing,
        ]);
        $before = $this->workflowStateSnapshot();

        $report = EmbeddedV2HistoryImport::import($bundle, [
            'dry_run' => $dryRun,
        ]);

        $this->assertSame('rejected', $report['status']);
        $this->assertContains('target.run_id_conflict', array_column($report['eligibility']['errors'], 'rule'));
        $this->assertSame(0, array_sum($report['rows']));
        $this->assertSame($before, $this->workflowStateSnapshot());
    }

    #[DataProvider('namespaceConflicts')]
    public function testItNeverAttachesAnImportedRunToAnotherNamespacesInstance(
        ?string $target,
        ?string $existing,
        bool $dryRun
    ): void {
        $bundle = $this->runningBundleWithOpenWork();
        $bundle['workflow']['namespace'] = $target;
        $bundle = $this->resealBundle($bundle);
        $this->clearWorkflowState();
        WorkflowInstance::query()->create([
            'id' => $bundle['workflow']['instance_id'],
            'namespace' => $existing,
            'workflow_class' => $bundle['workflow']['workflow_class'],
            'workflow_type' => $bundle['workflow']['workflow_type'],
            'run_count' => 7,
            'current_run_id' => (string) Str::ulid(),
        ]);
        $before = $this->workflowStateSnapshot();

        $report = EmbeddedV2HistoryImport::import($bundle, [
            'dry_run' => $dryRun,
        ]);

        $this->assertSame('rejected', $report['status']);
        $this->assertContains(
            'target.instance_namespace_conflict',
            array_column($report['eligibility']['errors'], 'rule')
        );
        $this->assertSame(0, array_sum($report['rows']));
        $this->assertSame($before, $this->workflowStateSnapshot());
    }

    public static function namespaceConflicts(): iterable
    {
        foreach ([
            'named' => ['tenant-a', 'tenant-b'],
            'null-target' => [null, 'tenant-b'],
            'null-existing' => ['tenant-a', null],
        ] as $label => [$target, $existing]) {
            foreach ([false, true] as $dryRun) {
                yield $label . ($dryRun ? '-preview' : '-write') => [$target, $existing, $dryRun];
            }
        }
    }

    public function testTheTransactionalInstanceLookupRechecksNamespaceAfterPreflight(): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $bundle['workflow']['namespace'] = 'tenant-a';
        $bundle = $this->resealBundle($bundle);
        $this->clearWorkflowState();
        WorkflowInstance::query()->create([
            'id' => $bundle['workflow']['instance_id'],
            'namespace' => 'tenant-a',
            'workflow_class' => $bundle['workflow']['workflow_class'],
            'workflow_type' => $bundle['workflow']['workflow_type'],
            'run_count' => 7,
        ]);
        $afterTransfer = null;
        $transferred = false;
        DB::listen(function ($query) use (&$transferred, &$afterTransfer, $bundle): void {
            if ($transferred || DB::transactionLevel() !== 0
                || ! str_contains($query->sql, 'select') || ! str_contains($query->sql, 'workflow_instances')) {
                return;
            }
            // The result of the preflight read is already materialized. A
            // concurrent transfer must not authorize attaching to its old scope.
            $transferred = true;
            WorkflowInstance::query()->whereKey($bundle['workflow']['instance_id'])->update([
                'namespace' => 'tenant-b',
            ]);
            $afterTransfer = $this->workflowStateSnapshot();
        });

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertTrue($transferred);
        $this->assertSame('rejected', $report['status']);
        $this->assertContains('target.write_failed', array_column($report['eligibility']['errors'], 'rule'));
        $this->assertSame(0, array_sum($report['rows']));
        $this->assertSame($afterTransfer, $this->workflowStateSnapshot());
    }

    public function testTheTransactionalInstanceLookupRejectsCaseFoldedConcurrentInstance(): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $bundle['workflow']['namespace'] = 'tenant-a';
        $bundle = $this->resealBundle($bundle);
        $this->clearWorkflowState();
        $foreignBefore = null;
        $inserted = false;
        DB::listen(static function ($query) use (&$inserted, &$foreignBefore, $bundle): void {
            if ($inserted || DB::transactionLevel() !== 0
                || ! str_contains($query->sql, 'select') || ! str_contains($query->sql, 'workflow_instances')) {
                return;
            }
            // The preflight did not find an instance. Simulate another actor
            // creating the same ID in a namespace that compares equal only
            // under a case-insensitive database collation.
            $inserted = true;
            $instance = WorkflowInstance::query()->create([
                'id' => $bundle['workflow']['instance_id'],
                'namespace' => 'TENANT-A',
                'workflow_class' => $bundle['workflow']['workflow_class'],
                'workflow_type' => $bundle['workflow']['workflow_type'],
                'run_count' => 7,
            ]);
            $foreignBefore = $instance->fresh()
                ->getAttributes();
        });

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertTrue($inserted);
        $this->assertSame('rejected', $report['status']);
        $this->assertContains('target.write_failed', array_column($report['eligibility']['errors'], 'rule'));
        $this->assertSame(0, array_sum($report['rows']));
        $this->assertSame($foreignBefore, WorkflowInstance::query()
            ->findOrFail($bundle['workflow']['instance_id'])
            ->getAttributes());
    }

    public function testTheTransactionalInstanceLookupAcceptsSameNamespaceConcurrentInstance(): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $bundle['workflow']['namespace'] = 'tenant-a';
        $bundle = $this->resealBundle($bundle);
        $this->clearWorkflowState();
        $inserted = false;
        DB::listen(static function ($query) use (&$inserted, $bundle): void {
            if ($inserted || DB::transactionLevel() !== 0
                || ! str_contains($query->sql, 'select') || ! str_contains($query->sql, 'workflow_instances')) {
                return;
            }
            $inserted = true;
            WorkflowInstance::query()->create([
                'id' => $bundle['workflow']['instance_id'],
                'namespace' => 'tenant-a',
                'workflow_class' => $bundle['workflow']['workflow_class'],
                'workflow_type' => $bundle['workflow']['workflow_type'],
                'business_key' => 'preserved-concurrent-instance',
                'visibility_labels' => [
                    'fixture' => 'preserved',
                ],
                'run_count' => 7,
            ]);
        });

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertTrue($inserted);
        $this->assertSame('imported', $report['status']);
        $instance = WorkflowInstance::query()->findOrFail($bundle['workflow']['instance_id']);
        $this->assertSame('tenant-a', $instance->namespace);
        $this->assertSame($bundle['workflow']['run_id'], $instance->current_run_id);
        $this->assertSame(7, (int) $instance->run_count);
        $this->assertSame('preserved-concurrent-instance', $instance->business_key);
        $this->assertSame([
            'fixture' => 'preserved',
        ], $instance->visibility_labels);
        $before = $this->workflowStateSnapshot();
        $this->assertSame('already_imported', EmbeddedV2HistoryImport::import($bundle)['status']);
        $this->assertSame($before, $this->workflowStateSnapshot());
    }

    public function testImportRejectsAnInstanceWhoseNamespaceChangesWhenLoadedForWrite(): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $bundle['workflow']['namespace'] = 'tenant-a';
        $bundle = $this->resealBundle($bundle);
        $this->clearWorkflowState();
        WorkflowInstance::query()->create([
            'id' => $bundle['workflow']['instance_id'],
            'namespace' => 'tenant-a',
            'workflow_class' => $bundle['workflow']['workflow_class'],
            'workflow_type' => $bundle['workflow']['workflow_type'],
            'run_count' => 7,
        ]);
        $before = $this->workflowStateSnapshot();
        $changed = false;
        WorkflowInstance::retrieved(static function (WorkflowInstance $instance) use (&$changed, $bundle): void {
            if (! $changed && $instance->id === $bundle['workflow']['instance_id']
                && $instance->getConnection()
                    ->transactionLevel() !== 0) {
                $changed = true;
                $instance->namespace = 'TENANT-A';
            }
        });

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertTrue($changed);
        $this->assertSame('rejected', $report['status']);
        $this->assertContains('target.write_failed', array_column($report['eligibility']['errors'], 'rule'));
        $this->assertSame(0, array_sum($report['rows']));
        $this->assertSame($before, $this->workflowStateSnapshot());
    }

    public function testItCanImportANewRunIntoAnExistingInstanceInTheSameNamespace(): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $bundle['workflow']['namespace'] = 'tenant-a';
        $bundle = $this->resealBundle($bundle);
        $this->clearWorkflowState();
        WorkflowInstance::query()->create([
            'id' => $bundle['workflow']['instance_id'],
            'namespace' => 'tenant-a',
            'workflow_class' => $bundle['workflow']['workflow_class'],
            'workflow_type' => $bundle['workflow']['workflow_type'],
            'run_count' => 7,
        ]);

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertSame('imported', $report['status']);
        $this->assertSame(0, $report['rows']['workflow_instances']);
        $this->assertSame(1, $report['rows']['workflow_runs']);
        $instance = WorkflowInstance::query()->findOrFail($bundle['workflow']['instance_id']);
        $this->assertSame('tenant-a', $instance->namespace);
        $this->assertSame(7, (int) $instance->run_count);
        $this->assertSame($bundle['workflow']['run_id'], $instance->current_run_id);
    }

    public function testContractPublishesImportRulesAndAuditMarkers(): void
    {
        $manifest = EmbeddedV2ImportContract::manifest();

        $this->assertSame('durable-workflow.v2.embedded-v2-import.contract', $manifest['schema']);
        $this->assertSame(2, $manifest['version']);
        $this->assertSame(HistoryExport::SCHEMA, $manifest['history_export']['schema']);
        $this->assertSame(2, $manifest['history_export']['schema_version']);
        $this->assertSame('workflow:v2:history-import {bundle}', $manifest['import']['command']);
        $this->assertSame(['embedded'], $manifest['eligibility']['supported_source_runtimes']);
        $this->assertSame('out_of_scope', $manifest['eligibility']['v1_history']);
        $this->assertSame(3, $manifest['eligibility']['terminal_run_rules']['closed_turn_bundle_schema_version']);
        $this->assertContains('import_source', $manifest['visibility_and_audit']['workflow_run_columns']);
        $this->assertSame('embedded_v2_import', $manifest['visibility_and_audit']['summary_engine_source']);
    }

    public function testItImportsAnEligibleRunningEmbeddedRunAndRebuildsServerState(): void
    {
        Carbon::setTestNow('2026-05-05 12:00:00');
        $this->beforeApplicationDestroyed(static function (): void {
            Carbon::setTestNow();
        });

        $bundle = $this->runningBundleWithOpenWork();
        $runId = $bundle['workflow']['run_id'];
        $this->clearWorkflowState();

        $report = EmbeddedV2HistoryImport::import($bundle, [
            'namespace' => 'server-production',
            'import_id' => 'operator-import-001',
        ]);

        $this->assertSame('imported', $report['status']);
        $this->assertSame('operator-import-001', $report['import_id']);
        $this->assertSame(1, $report['rows']['workflow_runs']);
        $this->assertSame(2, $report['rows']['workflow_tasks']);
        $this->assertSame(1, $report['rows']['activity_executions']);
        $this->assertSame(1, $report['rows']['workflow_run_timers']);

        /** @var WorkflowRun $run */
        $run = WorkflowRun::query()->findOrFail($runId);
        $this->assertSame('server-production', $run->namespace);
        $this->assertSame('embedded_v2', $run->import_source);
        $this->assertSame('operator-import-001', $run->import_id);
        $this->assertSame($bundle['dedupe_key'], $run->import_dedupe_key);
        $this->assertNotNull($run->imported_at);

        /** @var WorkflowRunSummary $summary */
        $summary = WorkflowRunSummary::query()->findOrFail($runId);
        $this->assertSame('embedded_v2_import', $summary->engine_source);
        $this->assertSame('server-production', $summary->namespace);
        $this->assertTrue((bool) $summary->is_current_run);
        $this->assertSame(1, ActivityExecution::query()->where('workflow_run_id', $runId)->count());
        $this->assertSame(1, WorkflowTimer::query()->where('workflow_run_id', $runId)->count());

        $again = EmbeddedV2HistoryImport::import($bundle, [
            'namespace' => 'server-production',
        ]);

        $this->assertSame('already_imported', $again['status']);
    }

    public function testItRejectsLeasedEmbeddedTasksWithoutWritingRows(): void
    {
        $bundle = $this->runningBundleWithOpenWork(TaskStatus::Leased);
        $runId = $bundle['workflow']['run_id'];
        $this->clearWorkflowState();

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertSame('rejected', $report['status']);
        $this->assertContains('tasks.leased_task_present', array_column($report['eligibility']['errors'], 'rule'));
        $this->assertFalse(WorkflowRun::query()->whereKey($runId)->exists());
        $this->assertSame(0, WorkflowHistoryEvent::query()->where('workflow_run_id', $runId)->count());
    }

    public function testItRejectsStandaloneServerExports(): void
    {
        config([
            'server.topology.shape' => 'standalone_server',
            'server.topology.process_class' => 'server_http_node',
        ]);

        $bundle = $this->runningBundleWithOpenWork();
        $runId = $bundle['workflow']['run_id'];
        $this->assertSame('standalone_server', $bundle['workflow']['source_runtime']);
        $this->clearWorkflowState();

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertSame('rejected', $report['status']);
        $this->assertContains(
            'workflow.source_runtime_unsupported',
            array_column($report['eligibility']['errors'], 'rule'),
        );
        $this->assertFalse(WorkflowRun::query()->whereKey($runId)->exists());
    }

    public function testItRejectsJsonAsTheTopLevelPayloadCodecWithoutWritingRows(): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $runId = $bundle['workflow']['run_id'];
        $bundle['payloads']['codec'] = 'json';
        $bundle = $this->resealBundle($bundle);
        $this->clearWorkflowState();

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertSame('rejected', $report['status']);
        $this->assertContains('payload_codec.unsupported', array_column($report['eligibility']['errors'], 'rule'));
        $this->assertStringContainsString(
            'payloads.codec',
            implode(' ', array_column($report['eligibility']['errors'], 'message')),
        );
        $this->assertFalse(WorkflowRun::query()->whereKey($runId)->exists());
        $this->assertSame(0, WorkflowHistoryEvent::query()->where('workflow_run_id', $runId)->count());
    }

    public function testItRejectsJsonInANestedHistoryPayloadWithoutWritingRows(): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $runId = $bundle['workflow']['run_id'];
        $bundle['history_events'][] = [
            'id' => (string) Str::ulid(),
            'sequence' => 2,
            'type' => HistoryEventType::ActivityCompleted->value,
            'payload' => [
                'result' => [
                    'codec' => 'json',
                    'blob' => '{"status":"completed"}',
                ],
            ],
            'recorded_at' => now()
                ->toJSON(),
        ];
        $bundle = $this->resealBundle($bundle);
        $this->clearWorkflowState();

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertSame('rejected', $report['status']);
        $this->assertContains('payload_codec.unsupported', array_column($report['eligibility']['errors'], 'rule'));
        $this->assertStringContainsString(
            'history_events.1.payload.result.codec',
            implode(' ', array_column($report['eligibility']['errors'], 'message')),
        );
        $this->assertFalse(WorkflowRun::query()->whereKey($runId)->exists());
        $this->assertSame(0, WorkflowHistoryEvent::query()->where('workflow_run_id', $runId)->count());
    }

    public function testItRoundTripsCodecLookingMemoAndSearchAttributeData(): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $runId = $bundle['workflow']['run_id'];

        /** @var WorkflowRun $sourceRun */
        $sourceRun = WorkflowRun::query()->findOrFail($runId);
        $memoValue = [
            'payload_codec' => 'json',
            'details_payload_codec' => 'customer-codec',
            'nested' => [
                'codec' => 'json',
                'blob' => 'user data',
            ],
        ];
        $this->createMemo($sourceRun, 'codec_metadata', $memoValue);
        $this->createMemo($sourceRun, 'payload_codec', 'json');
        $this->createSearchAttribute($sourceRun, 'payload_codec', 'json');

        WorkflowHistoryEvent::record($sourceRun, HistoryEventType::MemoUpserted, [
            'sequence' => 2,
            'entries' => MemoPayload::envelope([
                'codec_metadata' => $memoValue,
                'payload_codec' => 'json',
            ]),
            'merged' => MemoPayload::envelope([
                'codec_metadata' => $memoValue,
                'payload_codec' => 'json',
            ]),
        ]);
        WorkflowHistoryEvent::record($sourceRun, HistoryEventType::SearchAttributesUpserted, [
            'sequence' => 3,
            'attributes' => [
                'payload_codec' => 'json',
            ],
            'merged' => [
                'payload_codec' => 'json',
            ],
        ]);

        $bundle = HistoryExport::forRun($sourceRun->fresh());
        $this->clearWorkflowState();

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertSame('imported', $report['status']);

        /** @var WorkflowRun $importedRun */
        $importedRun = WorkflowRun::query()->findOrFail($runId);
        $roundTrip = HistoryExport::forRun($importedRun->fresh());

        $this->assertSame($bundle['workflow']['memo'], $roundTrip['workflow']['memo']);
        $this->assertSame($bundle['workflow']['search_attributes'], $roundTrip['workflow']['search_attributes']);

        $memoEvent = collect($roundTrip['history_events'])->firstWhere('type', HistoryEventType::MemoUpserted->value);
        $searchEvent = collect($roundTrip['history_events'])
            ->firstWhere('type', HistoryEventType::SearchAttributesUpserted->value);

        $this->assertIsArray($memoEvent);
        $this->assertIsArray($searchEvent);
        $memoEntries = MemoPayload::decodeEntries($memoEvent['payload']['entries']);
        $this->assertEquals($memoValue, $memoEntries['codec_metadata']);
        $this->assertSame('json', $memoEntries['payload_codec']);
        $this->assertSame('json', $searchEvent['payload']['attributes']['payload_codec']);
    }

    public function testItRejectsJsonAndUnknownCodecsAtEveryPayloadRowDeclaration(): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $this->clearWorkflowState();

        $mutations = [
            'payloads.codec' => static function (array &$candidate, string $codec): void {
                $candidate['payloads']['codec'] = $codec;
            },
            'payloads.output.codec' => static function (array &$candidate, string $codec): void {
                $candidate['payloads']['output']['codec'] = $codec;
            },
            'history_events.1.payload.payload_codec' => static function (array &$candidate, string $codec): void {
                $candidate['history_events'][] = [
                    'type' => HistoryEventType::ActivityCompleted->value,
                    'payload' => [
                        'payload_codec' => $codec,
                        'result' => 'payload',
                    ],
                ];
            },
            'history_events.1.payload.activity.payload_codec' => static function (
                array &$candidate,
                string $codec,
            ): void {
                $candidate['history_events'][] = [
                    'type' => HistoryEventType::ActivityScheduled->value,
                    'payload' => [
                        'activity' => [
                            'payload_codec' => $codec,
                            'arguments' => 'payload',
                        ],
                    ],
                ];
            },
            'history_events.1.payload.exception.details_payload_codec' => static function (
                array &$candidate,
                string $codec,
            ): void {
                $candidate['history_events'][] = [
                    'type' => HistoryEventType::ActivityFailed->value,
                    'payload' => [
                        'exception' => [
                            'details' => 'payload',
                            'details_payload_codec' => $codec,
                        ],
                    ],
                ];
            },
            'commands.0.payload_codec' => static function (array &$candidate, string $codec): void {
                $candidate['commands'][] = [
                    'payload_codec' => $codec,
                ];
            },
            'signals.0.payload_codec' => static function (array &$candidate, string $codec): void {
                $candidate['signals'][] = [
                    'payload_codec' => $codec,
                ];
            },
            'updates.0.payload_codec' => static function (array &$candidate, string $codec): void {
                $candidate['updates'][] = [
                    'payload_codec' => $codec,
                ];
            },
            'activities.0.payload_codec' => static function (array &$candidate, string $codec): void {
                $candidate['activities'][0]['payload_codec'] = $codec;
            },
            'payload_manifest.entries.0.codec' => static function (array &$candidate, string $codec): void {
                $candidate['payload_manifest']['entries'][0]['codec'] = $codec;
            },
        ];

        foreach (['json', 'customer-codec'] as $codec) {
            foreach ($mutations as $expectedPath => $mutate) {
                $candidate = $bundle;
                $mutate($candidate, $codec);

                $report = EmbeddedV2HistoryImport::import($this->resealBundle($candidate), [
                    'dry_run' => true,
                ]);
                $messages = implode(' ', array_column($report['eligibility']['errors'], 'message'));

                $this->assertSame('rejected', $report['status'], $expectedPath . ' accepted ' . $codec);
                $this->assertContains(
                    'payload_codec.unsupported',
                    array_column($report['eligibility']['errors'], 'rule'),
                    $expectedPath . ' accepted ' . $codec,
                );
                $this->assertStringContainsString($expectedPath, $messages);
            }
        }
    }

    public function testItRejectsUnsupportedCodecsInEveryPayloadEnvelopeShape(): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $this->clearWorkflowState();

        foreach (['json', 'customer-codec'] as $codec) {
            $inline = $bundle;
            $inline['payloads']['arguments']['data'] = [
                'codec' => $codec,
                'blob' => 'payload',
            ];

            $externalEnvelope = $bundle;
            $externalEnvelope['payloads']['arguments']['data'] = $this->externalStorageEnvelope(
                $codec,
                'unsupported-envelope-' . $codec,
            );

            $externalReference = $bundle;
            $externalReference['payloads']['arguments']['data'] = $this->externalStorageEnvelope(
                CodecRegistry::defaultCodec(),
                'unsupported-reference-' . $codec,
            );
            $externalReference['payloads']['arguments']['data']['external_storage']['codec'] = $codec;

            $cases = [
                'payloads.arguments.data.codec' => $inline,
                'payloads.arguments.data.codec (external)' => $externalEnvelope,
                'payloads.arguments.data.external_storage.codec' => $externalReference,
            ];

            foreach ($cases as $expectedPath => $candidate) {
                $report = EmbeddedV2HistoryImport::import($this->resealBundle($candidate), [
                    'dry_run' => true,
                ]);
                $messages = implode(' ', array_column($report['eligibility']['errors'], 'message'));
                $path = str_replace(' (external)', '', $expectedPath);

                $this->assertSame('rejected', $report['status'], $expectedPath . ' accepted ' . $codec);
                $this->assertContains(
                    'payload_codec.unsupported',
                    array_column($report['eligibility']['errors'], 'rule'),
                    $expectedPath . ' accepted ' . $codec,
                );
                $this->assertStringContainsString($path, $messages);
            }
        }
    }

    public function testItImportsExternalizedActivityPayloadEnvelopesWithoutDroppingReferences(): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $codec = is_string($bundle['payloads']['codec'] ?? null)
            ? $bundle['payloads']['codec']
            : CodecRegistry::defaultCodec();
        $arguments = $this->externalStorageEnvelope($codec, 'import-activity-arguments');
        $result = $this->externalStorageEnvelope($codec, 'import-activity-result');
        $bundle['activities'][0]['payload_codec'] = $codec;
        $bundle['activities'][0]['arguments'] = $arguments;
        $bundle['activities'][0]['result'] = $result;
        $bundle = $this->resealBundle($bundle);
        $runId = $bundle['workflow']['run_id'];
        $this->clearWorkflowState();

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertSame('imported', $report['status']);

        /** @var ActivityExecution $activity */
        $activity = ActivityExecution::query()
            ->where('workflow_run_id', $runId)
            ->firstOrFail();

        $this->assertIsString($activity->arguments);
        $this->assertIsString($activity->result);
        $this->assertStringStartsWith(ExternalPayloads::STORED_REFERENCE_PREFIX, $activity->arguments);
        $this->assertStringStartsWith(ExternalPayloads::STORED_REFERENCE_PREFIX, $activity->result);
        $this->assertSameJsonObject($arguments, ExternalPayloads::storedEnvelope($activity->arguments));
        $this->assertSameJsonObject($result, ExternalPayloads::storedEnvelope($activity->result));

        $export = HistoryExport::forRun(WorkflowRun::query()->findOrFail($runId));

        $this->assertSameJsonObject($arguments, $export['activities'][0]['arguments']);
        $this->assertSameJsonObject($result, $export['activities'][0]['result']);
    }

    public function testItImportsExternalizedRunCommandSignalAndUpdatePayloadEnvelopesWithoutDroppingReferences(): void
    {
        $bundle = $this->runningBundleWithOpenWork();
        $codec = is_string($bundle['payloads']['codec'] ?? null)
            ? $bundle['payloads']['codec']
            : CodecRegistry::defaultCodec();
        $runArguments = $this->externalStorageEnvelope($codec, 'import-run-arguments');
        $commandPayload = $this->externalStorageEnvelope($codec, 'import-command-payload');
        $signalArguments = $this->externalStorageEnvelope($codec, 'import-signal-arguments');
        $updateArguments = $this->externalStorageEnvelope($codec, 'import-update-arguments');
        $updateResult = $this->externalStorageEnvelope($codec, 'import-update-result');
        $runId = $bundle['workflow']['run_id'];
        $commandId = (string) Str::ulid();
        $signalCommandId = (string) Str::ulid();
        $updateCommandId = (string) Str::ulid();
        $now = now()
            ->toJSON();

        $bundle['payloads']['arguments']['data'] = $runArguments;
        $bundle['commands'] = [
            [
                'id' => $commandId,
                'sequence' => 1,
                'type' => 'start',
                'target_scope' => 'instance',
                'payload_codec' => $codec,
                'payload' => $commandPayload,
                'source' => 'embedded',
                'status' => 'accepted',
                'outcome' => 'started_new',
                'accepted_at' => $now,
                'applied_at' => $now,
            ],
            [
                'id' => $signalCommandId,
                'sequence' => 2,
                'type' => 'signal',
                'target_scope' => 'instance',
                'payload_codec' => $codec,
                'payload' => $this->externalStorageEnvelope($codec, 'import-signal-command-payload'),
                'source' => 'embedded',
                'status' => 'accepted',
                'outcome' => 'signal_received',
                'accepted_at' => $now,
                'applied_at' => $now,
            ],
            [
                'id' => $updateCommandId,
                'sequence' => 3,
                'type' => 'update',
                'target_scope' => 'instance',
                'payload_codec' => $codec,
                'payload' => $this->externalStorageEnvelope($codec, 'import-update-command-payload'),
                'source' => 'embedded',
                'status' => 'accepted',
                'outcome' => 'update_completed',
                'accepted_at' => $now,
                'applied_at' => $now,
            ],
        ];
        $bundle['signals'] = [
            [
                'id' => (string) Str::ulid(),
                'command_id' => $signalCommandId,
                'command_sequence' => 2,
                'workflow_sequence' => 1,
                'name' => 'external-signal',
                'target_scope' => 'instance',
                'status' => 'applied',
                'outcome' => 'signal_received',
                'payload_codec' => $codec,
                'arguments' => $signalArguments,
                'received_at' => $now,
                'applied_at' => $now,
                'closed_at' => $now,
            ],
        ];
        $bundle['updates'] = [
            [
                'id' => (string) Str::ulid(),
                'command_id' => $updateCommandId,
                'command_sequence' => 3,
                'workflow_sequence' => 2,
                'name' => 'external-update',
                'target_scope' => 'instance',
                'status' => 'completed',
                'outcome' => 'update_completed',
                'payload_codec' => $codec,
                'arguments' => $updateArguments,
                'result' => $updateResult,
                'accepted_at' => $now,
                'applied_at' => $now,
                'closed_at' => $now,
            ],
        ];
        $bundle = $this->resealBundle($bundle);
        $this->clearWorkflowState();

        $report = EmbeddedV2HistoryImport::import($bundle);

        $this->assertSame('imported', $report['status']);

        /** @var WorkflowRun $run */
        $run = WorkflowRun::query()->findOrFail($runId);
        /** @var WorkflowCommand $command */
        $command = WorkflowCommand::query()->findOrFail($commandId);
        /** @var WorkflowSignal $signal */
        $signal = WorkflowSignal::query()->where('workflow_command_id', $signalCommandId)->firstOrFail();
        /** @var WorkflowUpdate $update */
        $update = WorkflowUpdate::query()->where('workflow_command_id', $updateCommandId)->firstOrFail();

        $this->assertSameJsonObject($runArguments, ExternalPayloads::storedEnvelope($run->arguments));
        $this->assertSameJsonObject($commandPayload, ExternalPayloads::storedEnvelope($command->payload));
        $this->assertSameJsonObject($signalArguments, ExternalPayloads::storedEnvelope($signal->arguments));
        $this->assertSameJsonObject($updateArguments, ExternalPayloads::storedEnvelope($update->arguments));
        $this->assertSameJsonObject($updateResult, ExternalPayloads::storedEnvelope($update->result));

        $detail = RunDetailView::forRun($run->fresh());
        $detailCommand = collect($detail['commands'])->firstWhere('id', $commandId);
        $detailSignalCommand = collect($detail['commands'])->firstWhere('id', $signalCommandId);
        $detailUpdateCommand = collect($detail['commands'])->firstWhere('id', $updateCommandId);
        $detailSignal = collect($detail['signals'])->firstWhere('command_id', $signalCommandId);
        $detailUpdate = collect($detail['updates'])->firstWhere('command_id', $updateCommandId);

        $this->assertIsArray($detailCommand);
        $this->assertIsArray($detailSignalCommand);
        $this->assertIsArray($detailUpdateCommand);
        $this->assertIsArray($detailSignal);
        $this->assertIsArray($detailUpdate);
        $this->assertSameJsonObject($runArguments, $detail['arguments']);
        $this->assertSameJsonObject($commandPayload, $detailCommand['payload']);
        $this->assertNull($detailCommand['target_name']);
        $this->assertSame([], $detailCommand['validation_errors']);
        $this->assertSameJsonObject(
            $this->externalStorageEnvelope($codec, 'import-signal-command-payload'),
            $detailSignalCommand['payload']
        );
        $this->assertSameJsonObject(
            $this->externalStorageEnvelope($codec, 'import-update-command-payload'),
            $detailUpdateCommand['payload']
        );
        $this->assertSameJsonObject($signalArguments, $detailSignal['arguments']);
        $this->assertSameJsonObject($updateArguments, $detailUpdate['arguments']);
        $this->assertSameJsonObject($updateResult, $detailUpdate['result']);

        WorkflowSignal::query()->where('workflow_command_id', $signalCommandId)->delete();
        WorkflowUpdate::query()->where('workflow_command_id', $updateCommandId)->delete();

        $fallbackSignal = collect(RunSignalView::forRun($run->fresh()))->firstWhere('command_id', $signalCommandId);
        $fallbackUpdate = collect(RunUpdateView::forRun($run->fresh()))->firstWhere('command_id', $updateCommandId);

        $this->assertIsArray($fallbackSignal);
        $this->assertIsArray($fallbackUpdate);
        $this->assertSameJsonObject(
            $this->externalStorageEnvelope($codec, 'import-signal-command-payload'),
            $fallbackSignal['arguments']
        );
        $this->assertNull($fallbackSignal['name']);
        $this->assertSame([], $fallbackSignal['validation_errors']);
        $this->assertSameJsonObject(
            $this->externalStorageEnvelope($codec, 'import-update-command-payload'),
            $fallbackUpdate['arguments']
        );
        $this->assertNull($fallbackUpdate['name']);
        $this->assertSame([], $fallbackUpdate['validation_errors']);
    }

    /**
     * @return array{array<string, mixed>, string}
     */
    private function messageBundle(string $kind): array
    {
        $bundle = $this->runningBundleWithOpenWork();
        $bundle['workflow']['namespace'] = 'tenant-a';
        $commandId = (string) Str::ulid();
        $messageId = (string) Str::ulid();
        $bundle['commands'] = [[
            'id' => $commandId,
            'type' => $kind,
            'status' => 'accepted',
            'sequence' => 1,
            'payload_codec' => CodecRegistry::defaultCodec(),
            'accepted_at' => now()
                ->toJSON(),
        ]];
        $bundle[$kind === 'signal' ? 'signals' : 'updates'] = [[
            'id' => $messageId,
            'command_id' => $commandId,
            'name' => 'imported-message',
            'status' => $kind === 'signal' ? 'received' : 'accepted',
            'arguments' => Serializer::serialize(['fixture']),
            'payload_codec' => CodecRegistry::defaultCodec(),
            'received_at' => now()
                ->toJSON(),
            'accepted_at' => now()
                ->toJSON(),
        ]];
        if ($kind === 'signal') {
            $bundle['history_events'][] = [
                'id' => (string) Str::ulid(),
                'sequence' => 2,
                'type' => 'SignalWaitOpened',
                'payload' => [
                    'sequence' => 1,
                    'signal_name' => 'imported-message',
                    'signal_wait_id' => 'import-wait',
                ],
                'recorded_at' => now()
                    ->toJSON(),
            ];
            $bundle['tasks'][0]['payload'] = [
                'resume_source_kind' => 'workflow_signal',
                'workflow_signal_id' => $messageId,
                'signal_name' => 'imported-message',
                'signal_wait_id' => 'import-wait',
            ];
        }

        return [$this->resealBundle($bundle), $messageId];
    }

    /**
     * @param array<string, mixed> $bundle
     * @return array<string, mixed>
     */
    private function movedMessageHistoryEvent(array $bundle, string $kind, string $commandId): array
    {
        $eventType = $kind === 'signal' ? HistoryEventType::SignalReceived->value : HistoryEventType::UpdateAccepted->value;

        return [
            'id' => (string) Str::ulid(),
            'sequence' => 99,
            'type' => $eventType,
            'workflow_command_id' => $commandId,
            'payload' => [
                'workflow_command_id' => $commandId,
                'workflow_instance_id' => $bundle['workflow']['instance_id'],
                'workflow_run_id' => $bundle['workflow']['run_id'],
                $kind === 'signal' ? 'signal_id' : 'update_id' => (string) Str::ulid(),
                $kind === 'signal' ? 'signal_name' : 'update_name' => 'continued-message',
                'command' => [
                    'id' => $commandId,
                    'type' => $kind,
                    'target_scope' => 'instance',
                    'status' => 'accepted',
                ],
            ],
            'recorded_at' => now()
                ->toJSON(),
        ];
    }

    /**
     * @return array{WorkflowRun, WorkflowRun, WorkflowTask, ActivityExecution, ActivityAttempt}
     */
    private function crossRunActivityReference(TaskStatus $taskStatus): array
    {
        $this->clearWorkflowState();
        $run = $this->createRuntimeRun('tenant-a', RunStatus::Waiting);
        $foreignRun = $this->createRuntimeRun('tenant-b', RunStatus::Cancelled);
        $attemptId = (string) Str::ulid();
        $execution = ActivityExecution::query()->create([
            'id' => (string) Str::ulid(),
            'workflow_run_id' => $foreignRun->id,
            'sequence' => 1,
            'activity_class' => 'ForeignActivity',
            'activity_type' => 'foreign.activity',
            'status' => ActivityStatus::Running->value,
            'payload_codec' => CodecRegistry::defaultCodec(),
            'attempt_count' => 1,
            'current_attempt_id' => $attemptId,
            'started_at' => now()
                ->subMinute(),
        ]);
        $task = WorkflowTask::query()->create([
            'id' => (string) Str::ulid(),
            'workflow_run_id' => $run->id,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Activity->value,
            'status' => $taskStatus->value,
            'payload' => [
                'activity_execution_id' => $execution->id,
            ],
            'available_at' => now()
                ->subMinutes(2),
            'leased_at' => $taskStatus === TaskStatus::Leased ? now()->subMinute() : null,
            'lease_owner' => $taskStatus === TaskStatus::Leased ? 'foreign-worker' : null,
            'lease_expires_at' => $taskStatus === TaskStatus::Leased ? now()->addMinute() : null,
            'attempt_count' => $taskStatus === TaskStatus::Leased ? 1 : 0,
        ]);
        $attempt = ActivityAttempt::query()->create([
            'id' => $attemptId,
            'workflow_run_id' => $foreignRun->id,
            'activity_execution_id' => $execution->id,
            'workflow_task_id' => $task->id,
            'attempt_number' => 1,
            'status' => ActivityAttemptStatus::Running->value,
            'lease_owner' => 'foreign-worker',
            'started_at' => now()
                ->subMinute(),
            'lease_expires_at' => now()
                ->addMinute(),
        ]);

        return [$run->refresh(), $foreignRun->refresh(), $task->refresh(), $execution->refresh(), $attempt->refresh()];
    }

    private function timerTaskForRun(WorkflowRun $run, string $timerId): WorkflowTask
    {
        return WorkflowTask::query()->create([
            'workflow_run_id' => $run->id,
            'namespace' => $run->namespace,
            'task_type' => TaskType::Timer,
            'status' => TaskStatus::Ready,
            'available_at' => now()
                ->subMinute(),
            'payload' => [
                'timer_id' => $timerId,
            ],
            'connection' => $run->connection,
            'queue' => $run->queue,
        ]);
    }

    private function createRuntimeRun(string $namespace, RunStatus $status): WorkflowRun
    {
        $instance = WorkflowInstance::query()->create([
            'id' => (string) Str::ulid(),
            'workflow_type' => 'runtime-reference',
            'workflow_class' => 'RuntimeReferenceWorkflow',
            'namespace' => $namespace,
            'run_count' => 1,
        ]);

        return WorkflowRun::query()->create([
            'id' => (string) Str::ulid(),
            'workflow_instance_id' => $instance->id,
            'run_number' => 1,
            'workflow_type' => 'runtime-reference',
            'workflow_class' => 'RuntimeReferenceWorkflow',
            'namespace' => $namespace,
            'status' => $status->value,
            'payload_codec' => CodecRegistry::defaultCodec(),
        ]);
    }

    private function otherMessageCommand(string $kind, ?string $namespace, ?string $commandId = null): WorkflowCommand
    {
        $instance = WorkflowInstance::query()->create([
            'id' => 'other-' . Str::ulid(),
            'workflow_type' => 'other',
            'workflow_class' => 'OtherWorkflow',
            'namespace' => $namespace,
            'run_count' => 1,
        ]);
        $run = WorkflowRun::query()->create([
            'id' => (string) Str::ulid(),
            'workflow_instance_id' => $instance->id,
            'run_number' => 1,
            'workflow_type' => 'other',
            'workflow_class' => 'OtherWorkflow',
            'namespace' => $namespace,
            'status' => 'waiting',
            'payload_codec' => CodecRegistry::defaultCodec(),
        ]);

        return WorkflowCommand::query()->create([
            'id' => $commandId ?? (string) Str::ulid(),
            'workflow_instance_id' => $instance->id,
            'workflow_run_id' => $run->id,
            'command_type' => $kind,
            'status' => 'accepted',
            'accepted_at' => now(),
            'message_sequence' => 1,
        ])->refresh();
    }

    /**
     * @return array{WorkflowRun, WorkflowCommand, string}
     */
    private function sharedInstanceMessage(string $kind, ?string $namespace): array
    {
        [$bundle, $messageId] = $this->messageBundle($kind);
        $this->clearWorkflowState();
        $this->assertSame('imported', EmbeddedV2HistoryImport::import($bundle)['status']);
        $command = $this->otherMessageCommand($kind, $namespace);
        $marker = 'shared-instance-command-' . Str::ulid();
        $command->forceFill([
            'source' => $marker,
        ])->save();
        $run = WorkflowRun::query()->findOrFail($bundle['workflow']['run_id']);
        $run->forceFill([
            'workflow_instance_id' => $command->workflow_instance_id,
            'run_number' => 2,
            'business_key' => null,
            'visibility_labels' => null,
        ])->save();
        $model = $kind === 'signal' ? WorkflowSignal::class : WorkflowUpdate::class;
        $model::query()->findOrFail($messageId)->forceFill([
            'workflow_instance_id' => $command->workflow_instance_id,
            'workflow_command_id' => $command->id,
        ])->save();

        return [$run->fresh(), $command->fresh(), $marker];
    }

    /**
     * @return array<string, mixed>
     */
    private function claimedRunSummary(WorkflowRun $run): array
    {
        $task = $run->tasks()
            ->where('task_type', TaskType::Workflow->value)->sole();
        $claim = app(DefaultWorkflowTaskBridge::class)->claimStatus($task->id);
        $this->assertTrue($claim['claimed'], json_encode($claim, JSON_THROW_ON_ERROR));

        return $run->summary()
            ->firstOrFail()
            ->toArray();
    }

    /**
     * @param array<string, mixed> $bundle
     */
    private function applyImportedMessage(array $bundle, string $kind, string $messageId): void
    {
        $bridge = app(DefaultWorkflowTaskBridge::class);
        $taskId = $bundle['tasks'][0]['id'];
        $this->assertTrue($bridge->claimStatus($taskId)['claimed']);
        $commands = $kind === 'signal' ? [] : [[
            'type' => 'complete_update',
            'update_id' => $messageId,
            'result' => Serializer::serialize('completed'),
            'payload_codec' => CodecRegistry::defaultCodec(),
        ]];
        $result = $bridge->complete($taskId, $commands);
        $this->assertTrue($result['completed'], json_encode($result));
    }

    /**
     * @return array<string, mixed>
     */
    private function workflowStateSnapshot(): array
    {
        $snapshot = [];
        foreach (['workflow_instances', 'workflow_runs', 'workflow_tasks', 'workflow_history_events',
            'workflow_commands', 'workflow_signal_records', 'workflow_updates', 'workflow_links',
            'activity_executions', 'activity_attempts', 'workflow_run_timers', 'workflow_failures',
            'workflow_run_summaries', 'workflow_run_waits', 'workflow_run_timeline_entries',
            'workflow_run_lineage_entries', 'workflow_run_timer_entries', 'workflow_memos', 'workflow_search_attributes'] as $table) {
            $snapshot[$table] = DB::table($table)->get()->map(static fn (object $row): array => (array) $row)->all();
        }

        return $snapshot;
    }

    /**
     * @return array<string, mixed>
     */
    private function runningBundleWithOpenWork(TaskStatus $workflowTaskStatus = TaskStatus::Ready): array
    {
        $instance = WorkflowInstance::query()->create([
            'id' => 'embedded-import-instance-' . Str::lower((string) Str::ulid()),
            'workflow_class' => 'App\\Workflows\\EmbeddedImportWorkflow',
            'workflow_type' => 'orders.import',
            'namespace' => 'embedded-production',
            'business_key' => 'order-123',
            'run_count' => 1,
            'started_at' => now()
                ->subMinutes(10),
        ]);

        /** @var WorkflowRun $run */
        $run = WorkflowRun::query()->create([
            'id' => (string) Str::ulid(),
            'workflow_instance_id' => $instance->id,
            'run_number' => 1,
            'workflow_class' => 'App\\Workflows\\EmbeddedImportWorkflow',
            'workflow_type' => 'orders.import',
            'namespace' => 'embedded-production',
            'business_key' => 'order-123',
            'status' => RunStatus::Waiting->value,
            'payload_codec' => config('workflows.serializer'),
            'arguments' => Serializer::serialize(['order-123']),
            'connection' => 'redis',
            'queue' => 'orders',
            'started_at' => now()
                ->subMinutes(10),
            'last_progress_at' => now()
                ->subMinute(),
        ]);

        $instance->forceFill([
            'current_run_id' => $run->id,
        ])->save();

        WorkflowHistoryEvent::record($run, HistoryEventType::WorkflowStarted, [
            'workflow_class' => 'App\\Workflows\\EmbeddedImportWorkflow',
            'workflow_type' => 'orders.import',
        ]);

        WorkflowTask::query()->create([
            'id' => (string) Str::ulid(),
            'workflow_run_id' => $run->id,
            'namespace' => 'embedded-production',
            'task_type' => TaskType::Workflow->value,
            'status' => $workflowTaskStatus->value,
            'payload' => [
                'reason' => 'import-test',
            ],
            'connection' => 'redis',
            'queue' => 'orders',
            'available_at' => now()
                ->subMinute(),
            'leased_at' => $workflowTaskStatus === TaskStatus::Leased ? now() : null,
            'lease_owner' => $workflowTaskStatus === TaskStatus::Leased ? 'embedded-worker-1' : null,
            'lease_expires_at' => $workflowTaskStatus === TaskStatus::Leased ? now()->addMinute() : null,
        ]);

        $activity = ActivityExecution::query()->create([
            'id' => (string) Str::ulid(),
            'workflow_run_id' => $run->id,
            'sequence' => 1,
            'activity_class' => 'App\\Activities\\ReserveInventory',
            'activity_type' => 'orders.reserve-inventory',
            'status' => ActivityStatus::Pending->value,
            'payload_codec' => config('workflows.serializer'),
            'arguments' => Serializer::serialize(['order-123']),
            'connection' => 'redis',
            'queue' => 'orders',
            'attempt_count' => 0,
        ]);

        WorkflowTask::query()->create([
            'id' => (string) Str::ulid(),
            'workflow_run_id' => $run->id,
            'namespace' => 'embedded-production',
            'task_type' => TaskType::Activity->value,
            'status' => TaskStatus::Ready->value,
            'payload' => [
                'activity_execution_id' => $activity->id,
            ],
            'connection' => 'redis',
            'queue' => 'orders',
            'available_at' => now()
                ->subMinute(),
        ]);

        WorkflowTimer::query()->create([
            'id' => (string) Str::ulid(),
            'workflow_run_id' => $run->id,
            'sequence' => 2,
            'status' => TimerStatus::Pending->value,
            'delay_seconds' => 60,
            'fire_at' => now()
                ->addMinute(),
        ]);

        return HistoryExport::forRun($run->fresh());
    }

    private function clearWorkflowState(): void
    {
        foreach ([
            'workflow_run_summaries',
            'workflow_run_waits',
            'workflow_run_timeline_entries',
            'workflow_run_timer_entries',
            'workflow_run_lineage_entries',
            'workflow_search_attributes',
            'workflow_memos',
            'workflow_history_events',
            'workflow_tasks',
            'activity_attempts',
            'activity_executions',
            'workflow_run_timers',
            'workflow_failures',
            'workflow_links',
            'workflow_signal_records',
            'workflow_updates',
            'workflow_commands',
            'workflow_runs',
            'workflow_instances',
        ] as $table) {
            DB::table($table)->delete();
        }
    }

    private function createMemo(WorkflowRun $run, string $key, mixed $value): void
    {
        $memo = new WorkflowMemo([
            'workflow_run_id' => $run->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'key' => $key,
            'upserted_at_sequence' => 1,
            'inherited_from_parent' => false,
        ]);
        $memo->setValue($value);
        $memo->save();
    }

    private function createSearchAttribute(WorkflowRun $run, string $key, mixed $value): void
    {
        $attribute = new WorkflowSearchAttribute([
            'workflow_run_id' => $run->id,
            'workflow_instance_id' => $run->workflow_instance_id,
            'key' => $key,
            'upserted_at_sequence' => 1,
            'inherited_from_parent' => false,
        ]);
        $attribute->setTypedValueWithInference($value);
        $attribute->save();
    }

    /**
     * @return array{codec: string, external_storage: array{schema: string, uri: string, sha256: string, size_bytes: int, codec: string}}
     */
    private function externalStorageEnvelope(string $codec, string $label): array
    {
        return [
            'codec' => $codec,
            'external_storage' => [
                'schema' => ExternalPayloadReference::SCHEMA,
                'uri' => 'local://embedded-history-import-test/' . $label,
                'sha256' => hash('sha256', $label),
                'size_bytes' => strlen($label),
                'codec' => $codec,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $bundle
     * @return array<string, mixed>
     */
    private function resealBundle(array $bundle): array
    {
        unset($bundle['integrity']);

        $canonicalJson = json_encode(
            self::canonicalize($bundle),
            JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        );

        $bundle['integrity'] = [
            'canonicalization' => 'json-recursive-ksort-v1',
            'checksum_algorithm' => 'sha256',
            'checksum' => hash('sha256', $canonicalJson),
            'signature_algorithm' => null,
            'signature' => null,
            'key_id' => null,
        ];

        return $bundle;
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::canonicalize($item), $value);
        }

        $canonical = [];

        foreach ($value as $key => $item) {
            $canonical[$key] = self::canonicalize($item);
        }

        ksort($canonical, SORT_STRING);

        return $canonical;
    }
}
