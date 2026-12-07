<?php

declare(strict_types=1);

namespace Tests\Unit\V2;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidationFactory;
use Illuminate\Validation\ValidationException;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\V2\TestPortableActivityCausesWorkflow;
use Tests\Fixtures\V2\TestReplayMapOrderWorkflow;
use Tests\Fixtures\V2\TestTracingReplayWorkflow;
use Tests\Support\ProtectedReplayFixture;
use Throwable;
use Workflow\Serializers\Serializer;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowServiceCall;
use Workflow\V2\Support\ActivitySnapshot;
use Workflow\V2\Support\CooperativeCancellationDelivery;
use Workflow\V2\Support\ExecutionTracing;
use Workflow\V2\Support\FailedRunRedrivePlan;
use Workflow\V2\Support\HistoryEventPayloadContract;
use Workflow\V2\Support\PortableLocalActivityPreparation;
use Workflow\V2\Support\PreparedLocalRetryPolicy;
use Workflow\V2\Support\ServiceCallCancellationOrigin;
use Workflow\V2\Support\WorkflowFiberRunner;
use Workflow\V2\Support\WorkflowReplayer;
use Workflow\V2\Support\WorkflowStep;
use Workflow\V2\Support\WorkflowStepHistory;
use Workflow\V2\Workflow;

final class ReplayRegressionCorpusTest extends TestCase
{
    private const FIXTURE_DIR = __DIR__ . '/../../Fixtures/V2/ReplayRegression';

    private const FIXTURE_SCHEMA = 'durable-workflow.replay-regression/v1';

    private const REPLAY_CONSUMERS = [
        'embedded-history-import',
        'query-state-replayer',
        'workflow-executor',
        'workflow-fiber-runner',
    ];

    private Container $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $application = new Application(dirname(__DIR__, 3));
        $application->instance('config', new Repository([
            'app' => [
                'name' => 'Embedded Upgrade Host',
            ],
        ]));
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $fixture
     */
    #[DataProvider('replayRegressionFixtures')]
    public function testFixtureExecutesThroughColdReplayRunner(array $fixture): void
    {
        if (isset($fixture['portable_export'])) {
            $this->assertPortableActivityFailureReplay($fixture);

            return;
        }

        $this->assertHistoryPayloadContract($fixture);
        if (isset($fixture['protected_payload'])) {
            $this->assertStepMatches($fixture['expected'], ProtectedReplayFixture::step($fixture), $fixture['id']);

            return;
        }
        if (isset($fixture['reservation_replay'])) {
            $scheduled = array_values(array_filter($fixture['history'], static fn (array $event): bool =>
                $event['event_type'] === 'ChildWorkflowScheduled'))[0];
            try {
                \Workflow\V2\StateMachine\Binding\ChildReservationStore::assertRecordedCommand(
                    $scheduled['payload']['child_reservation'],
                    $fixture['reservation_replay']['current'],
                );
                $this->fail('A recorded reservation was silently removed during cold replay.');
            } catch (\LogicException $error) {
                $this->assertSame('refused', $fixture['reservation_replay']['expected']);
                $this->assertStringContainsString('recorded native child reservation differs', $error->getMessage());
            }
        }
        if (isset($fixture['redrive_plan'])) {
            $this->assertRetriedActivityRedrivePlan($fixture);
        }

        if (in_array(
            $fixture['id'],
            ['nexus-owned-cancellation-origin', 'nexus-cooperative-original-call-cold-replay'],
            true
        )) {
            $origin = $fixture['cancellation_origin'];
            $caller = new WorkflowRun($origin['caller_run']);
            $caller->setRelation('historyEvents', collect($fixture['history'])->map(
                static fn (array $event): WorkflowHistoryEvent => new WorkflowHistoryEvent([
                    ...$event,
                    'workflow_run_id' => $caller->id,
                ])
            ));
            $this->assertNull(ServiceCallCancellationOrigin::validateOwnership(
                new WorkflowServiceCall($origin['service_call']),
                $caller,
                new WorkflowRun($origin['target_run'])
            ));
        }

        if ($fixture['id'] === 'root-delivery-scoped-operation-membership') {
            $run = new WorkflowRun([
                'cancellation_request_command_id' => 'request-1',
            ]);
            $run->setRelation('historyEvents', collect($fixture['history'])->map(
                static fn (array $event): WorkflowHistoryEvent => new WorkflowHistoryEvent($event),
            ));
            $this->assertSame('cancellation_delivery_requires_scope', CooperativeCancellationDelivery::validate(
                $run,
                'request-1',
                2,
                'activity',
            ));
        }

        $workflow = $fixture['workflow'];
        $workflowClass = $workflow['type'];

        $this->assertIsString($workflowClass);
        $this->assertTrue(
            is_a($workflowClass, Workflow::class, true),
            sprintf('Replay fixture workflow [%s] must be an autoloadable V2 workflow.', $workflowClass),
        );

        if ($fixture['id'] === 'workflow-fiber-observability-context') {
            $this->assertWorkflowFiberObservabilityContext($fixture);

            return;
        }

        if (isset($fixture['expected_failure'])) {
            try {
                WorkflowFiberRunner::forClass(
                    $workflowClass,
                    'regression-corpus-' . $fixture['id'],
                    'regression-corpus-run-' . $fixture['id'],
                    $workflow['arguments'],
                    $workflow['payload_codec'],
                    $fixture['history'],
                )->step();
            } catch (Throwable $exception) {
                $this->assertSame($fixture['expected_failure']['exception'], $exception::class);
                if ($fixture['expected_failure']['type'] === 'unsupported_payload_codec') {
                    $this->assertStringContainsString('unsupported_payload_codec', $exception->getMessage());
                    $this->assertStringContainsString('HTTP document transport', $exception->getMessage());
                }

                return;
            }

            $this->fail("{$fixture['id']} did not reject its malformed replay history.");
        }

        $profiledWorkflow = null;
        if (in_array(
            $fixture['id'],
            ['replay-unrelated-payload-read-budget', 'prepared-v1-policy-refusal-legacy-zero-tail'],
            true
        )) {
            if ($fixture['id'] === 'prepared-v1-policy-refusal-legacy-zero-tail') {
                $this->assertPreparedV1RefusesTheVersionedPolicy($fixture);
            }
            Container::getInstance()->resolving(
                $workflowClass,
                static function (Workflow $instance) use (&$profiledWorkflow): void {
                    $profiledWorkflow = $instance;
                },
            );
        }

        $runner = WorkflowFiberRunner::forClass(
            $workflowClass,
            'regression-corpus-' . $fixture['id'],
            'regression-corpus-run-' . $fixture['id'],
            $workflow['arguments'],
            $workflow['payload_codec'],
            $fixture['history'] ?? [],
            // Only a fixture that carries the task's replay_clock passes it.
            ...(isset($fixture['worker_task']['replay_clock'])
                ? [
                    'replayClock' => $fixture['worker_task']['replay_clock'],
                ]
                : []),
        );

        if ($fixture['id'] === 'replay-unrelated-payload-read-budget') {
            $this->assertInstanceOf(Workflow::class, $profiledWorkflow);
            $events = $profiledWorkflow->run->historyEvents->map(
                static function (WorkflowHistoryEvent $event): ReplayBudgetHistoryEvent {
                    $profiled = new ReplayBudgetHistoryEvent();
                    $profiled->setConnection($event->getConnectionName());
                    $profiled->setTable($event->getTable());
                    $profiled->setRawAttributes($event->getAttributes());
                    $profiled->setRelations($event->getRelations());
                    $profiled->exists = $event->exists;
                    $profiled->wasRecentlyCreated = $event->wasRecentlyCreated;

                    return $profiled;
                },
            );
            $profiledWorkflow->run->setRelation('historyEvents', $events);
            ReplayBudgetHistoryEvent::$startedPayloadReads = 0;
        }

        $step = $runner->step();

        if ($fixture['id'] === 'prepared-v1-policy-refusal-legacy-zero-tail') {
            $this->assertInstanceOf(Workflow::class, $profiledWorkflow);
            $retries = $profiledWorkflow->run->historyEvents
                ->where('event_type', HistoryEventType::ActivityRetryScheduled);
            $this->assertSame([120, 0], $retries->map(
                static fn (WorkflowHistoryEvent $event): int => $event->payload['retry_backoff_seconds']
            )->values()
                ->all());
            $scheduled = $profiledWorkflow->run->historyEvents
                ->firstWhere('event_type', HistoryEventType::ActivityScheduled);
            $this->assertSame(1, ActivitySnapshot::fromEvent($scheduled)['retry_policy']['snapshot_version']);
            $this->assertSame([120], ActivitySnapshot::fromEvent($scheduled)['retry_policy']['backoff_seconds']);
        }

        if ($fixture['id'] === 'replay-unrelated-payload-read-budget') {
            $this->assertSame(
                0,
                ReplayBudgetHistoryEvent::$startedPayloadReads,
                'Activity lookups must not decode start metadata already consumed during bridge initialization.',
            );
        }

        if (isset($fixture['command_sequence'])) {
            foreach ($fixture['command_sequence'] as $index => $expectedStep) {
                $this->assertStepMatches($expectedStep, $step, "{$fixture['id']} command step {$index}");

                if ($index < count($fixture['command_sequence']) - 1) {
                    $step = $runner->step($expectedStep['resume_with']);
                }
            }
        }

        $this->assertStepMatches($fixture['expected'], $step, "{$fixture['id']} final outcome");

        if ($fixture['id'] === 'worker-session-routing-cold-replay') {
            $scheduled = new WorkflowHistoryEvent($fixture['history'][1]);
            $this->assertSame(
                $fixture['history'][1]['payload']['activity']['worker_session'],
                ActivitySnapshot::fromEvent($scheduled)['worker_session'],
            );
        }

        if ($fixture['id'] === 'cooperative-delivery-before-wait-sequence') {
            $run = new WorkflowRun();
            $run->setRelation('historyEvents', collect($fixture['history'])->map(
                static fn (array $event): WorkflowHistoryEvent => new WorkflowHistoryEvent($event),
            ));
            $this->assertSame(2, WorkflowStepHistory::nextDurableCommandSequence($run));
        }
        if ($fixture['id'] === 'cooperative-parallel-delivery-sequence-span') {
            $run = new WorkflowRun();
            $run->setRelation('historyEvents', collect($fixture['history'])->map(
                static fn (array $event): WorkflowHistoryEvent => new WorkflowHistoryEvent($event),
            ));
            $this->assertSame(3, WorkflowStepHistory::nextDurableCommandSequence($run));
        }

        if (in_array($fixture['id'] ?? null, [
            'parallel-child-group-final-sibling-release',
            'parallel-child-group-durable-command-sequence',
        ], true)) {
            $this->assertParallelChildReplayPrefix($fixture, $step);
            $this->assertParallelChildSequenceEra($fixture);
        }

        if (($fixture['id'] ?? null) === 'durable-selection-recorded-winner') {
            $this->assertDurableSelectionMarkerAuthority($fixture, $step);
        }
    }

    public function testRawBlobsAndInlineEnvelopesProduceTheSameWorkflowResult(): void
    {
        $fixtures = self::replayRegressionFixtures();
        $fixture = $fixtures['workflow-fiber-activity-history-sequence'][0];
        $codec = 'avro';
        $this->assertSame($codec, $fixture['workflow']['payload_codec']);

        $blob = Serializer::serializeWithCodec($codec, 'Hello, Ada!');
        $rawHistory = $fixture['history'];
        $rawHistory[1]['payload']['payload_codec'] = $codec;
        $rawHistory[1]['payload']['result'] = $blob;
        $envelopeHistory = $rawHistory;
        unset($envelopeHistory[1]['payload']['payload_codec']);
        $envelopeHistory[1]['payload']['result'] = [
            'codec' => $codec,
            'blob' => $blob,
        ];

        $fromRawBlob = $this->replayStep($fixture, $rawHistory, "{$codec}-raw");
        $fromInlineEnvelope = $this->replayStep($fixture, $envelopeHistory, "{$codec}-envelope");

        $this->assertStepMatches($fixture['expected'], $fromRawBlob, "Raw {$codec} history");
        $this->assertStepMatches($fixture['expected'], $fromInlineEnvelope, "Inline {$codec} history");
        $this->assertSame(
            $fromRawBlob->result,
            $fromInlineEnvelope->result,
            "Inline {$codec} history produced a different workflow result.",
        );
    }

    public function testAlternateAvroMapOrdersRemainObservableToTheRunner(): void
    {
        $golden = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../resources/protocol/avro-value-v1-golden.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $expectedResults = [
            [
                'top_level_keys' => ['outer', 'tail'],
                'nested_keys' => ['left', 'right'],
            ],
            [
                'top_level_keys' => ['tail', 'outer'],
                'nested_keys' => ['right', 'left'],
            ],
        ];

        foreach ($golden['alternate_map_orders'][0]['wire_base64'] as $index => $blob) {
            $step = WorkflowFiberRunner::forClass(
                TestReplayMapOrderWorkflow::class,
                'alternate-avro-map-order',
                'alternate-avro-map-order-run',
                [],
                'avro',
                [[
                    'sequence' => 1,
                    'event_type' => 'WorkflowStarted',
                    'payload' => [],
                ], [
                    'sequence' => 7,
                    'event_type' => 'ActivityCompleted',
                    'payload' => [
                        'sequence' => 7,
                        'payload_codec' => 'avro',
                        'result' => $blob,
                    ],
                ]],
            )->step();

            self::assertTrue($step->completed);
            self::assertSame('complete_workflow', $step->command['type']);
            self::assertSame($expectedResults[$index], $step->result);
        }
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function replayRegressionFixtures(): array
    {
        $paths = glob(self::FIXTURE_DIR . '/*.json') ?: [];
        sort($paths);

        self::assertNotSame([], $paths, 'Expected at least one executable replay-regression fixture.');

        $fixtures = [];
        foreach ($paths as $path) {
            $fixture = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

            self::assertIsArray($fixture);
            self::assertSame(self::FIXTURE_SCHEMA, $fixture['fixture_schema'] ?? null);
            self::assertIsString($fixture['id'] ?? null);
            self::assertContains('php', $fixture['bindings'] ?? []);
            self::assertIsArray($fixture['workflow'] ?? null);
            self::assertIsArray($fixture['workflow']['arguments'] ?? null);
            self::assertIsString($fixture['workflow']['payload_codec'] ?? null);
            $consumers = $fixture['consumers'] ?? ['workflow-fiber-runner'];
            self::assertIsArray($consumers);
            self::assertNotSame([], $consumers);
            self::assertSame(array_values(array_unique($consumers)), $consumers);
            foreach ($consumers as $consumer) {
                self::assertContains($consumer, self::REPLAY_CONSUMERS);
            }
            self::assertContains('workflow-fiber-runner', $consumers);
            $hasExpected = isset($fixture['expected']);
            $hasExpectedFailure = isset($fixture['expected_failure']);
            self::assertNotSame(
                $hasExpected,
                $hasExpectedFailure,
                "{$fixture['id']} must provide exactly one expected outcome.",
            );
            if ($hasExpected) {
                self::assertIsArray($fixture['expected']);
            } else {
                self::assertIsArray($fixture['expected_failure']);
                $failureFields = array_keys($fixture['expected_failure']);
                sort($failureFields);
                self::assertSame(['exception', 'type'], $failureFields);
                self::assertNotSame('', $fixture['expected_failure']['exception'] ?? '');
                self::assertNotSame('', $fixture['expected_failure']['type'] ?? '');
            }

            $hasHistory = isset($fixture['history']);
            $hasCommandSequence = isset($fixture['command_sequence']);
            self::assertNotSame(
                $hasHistory,
                $hasCommandSequence,
                "{$fixture['id']} must provide exactly one executable replay input.",
            );

            $fixtures[$fixture['id']] = [$fixture];
        }

        return $fixtures;
    }

    private function assertRetriedActivityRedrivePlan(array $fixture): void
    {
        $scenario = $fixture['redrive_plan'];
        $runWithHistory = static function (array $history) use ($scenario): WorkflowRun {
            $run = new WorkflowRun([
                ...($scenario['source_run'] ?? []),
                'status' => RunStatus::Failed,
                'payload_codec' => 'avro',
            ]);
            $run->setRelation('historyEvents', collect($history)->map(
                static fn (array $event): WorkflowHistoryEvent => new WorkflowHistoryEvent($event)
            ));
            return $run;
        };
        $plan = FailedRunRedrivePlan::forRun($runWithHistory($scenario['source_history']));
        $expected = $scenario['expected'];
        $this->assertSame($expected['eligible'], $plan['eligible'], $fixture['id'] . ': ' . $plan['reason']);
        $this->assertNull($plan['reason']);
        $this->assertSame($expected['resume_step_sequence'], $plan['resume_step_sequence']);
        $this->assertCount($expected['completed_count'], $plan['completed']);
        $this->assertSame($expected['reused_event_types'], array_map(
            static fn (array $step): string => $step['event_type']->value,
            $plan['reused_steps']
        ));
        foreach ($scenario['refusals'] as $case) {
            $history = $scenario['source_history'];
            $history[$case['event_index']]['payload'][$case['field']] = $case['value'];
            $rejected = FailedRunRedrivePlan::forRun($runWithHistory($history));
            $this->assertFalse($rejected['eligible'], $fixture['id'] . ': ' . $case['field']);
            $this->assertSame($case['reason'], $rejected['reason']);
            $this->assertSame([], $rejected['reused_steps']);
        }
    }

    private function assertPreparedV1RefusesTheVersionedPolicy(array $fixture): void
    {
        $policy = $fixture['unqualified_preparation_policy'];
        $this->assertSame(2, PreparedLocalRetryPolicy::normalize($policy)['snapshot_version']);
        $container = new Container();
        $translator = new Translator(new ArrayLoader(), 'en');
        $container->instance('validator', new ValidationFactory($translator, $container));
        $prior = Facade::getFacadeApplication();
        Facade::clearResolvedInstance('validator');
        Facade::setFacadeApplication($container);
        try {
            PortableLocalActivityPreparation::normalizeDescriptor([
                'type' => 'record_local_activity',
                'activity_type' => $fixture['history'][1]['payload']['activity_type'],
                'arguments' => Serializer::serializeWithCodec('avro', $fixture['workflow']['arguments']),
                'payload_codec' => 'avro',
                'retry_policy' => $policy,
            ]);
            $this->fail('Prepared v1 discarded the versioned policy instead of refusing it.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('local_activity.retry_policy', $error->errors());
        } finally {
            Facade::clearResolvedInstance('validator');
            Facade::setFacadeApplication($prior);
        }
    }

    private function assertWorkflowFiberObservabilityContext(array $fixture): void
    {
        $exporter = new InMemoryExporter();
        $provider = new TracerProvider(new SimpleSpanProcessor($exporter));
        $scope = Configurator::create()->withTracerProvider($provider)->activate();
        $initial = Context::getCurrent();
        TestTracingReplayWorkflow::$contexts = [];
        $runner = null;
        $fields = [];
        try {
            $step = ExecutionTracing::workflow([
                'workflow_run_id' => 'replay-origin',
                'namespace' => '0',
                'task_id' => 'original-task',
            ], null, static function () use ($fixture, &$runner, &$fields): WorkflowStep {
                $fields = ExecutionTracing::current();
                $runner = WorkflowFiberRunner::forClass(
                    $fixture['workflow']['type'],
                    'replay-origin',
                    'replay-origin',
                    $fixture['workflow']['arguments'],
                    $fixture['workflow']['payload_codec'],
                );

                return $runner->step();
            }, enabled: true);
            $this->assertStepMatches($fixture['command_sequence'][0], $step, 'Original context first step');
            $this->assertSame($initial, Context::getCurrent());
            $step = ExecutionTracing::workflow([
                'workflow_run_id' => 'unrelated-run',
                'task_id' => 'unrelated-task',
            ], null, static fn (): WorkflowStep => $runner->step(
                $fixture['command_sequence'][0]['resume_with']
            ), enabled: true);
            $this->assertStepMatches($fixture['expected'], $step, 'Original context resumed step');
            $this->assertSame([$fields, $fields], TestTracingReplayWorkflow::$contexts);
            $this->assertSame($initial, Context::getCurrent());
            $this->assertSame([], ExecutionTracing::current());
            // Replaying an activity outcome never executes or traces that activity again.
            $this->assertCount(2, $exporter->getSpans());
            foreach ($exporter->getSpans() as $span) {
                $this->assertSame('durable.workflow.task', $span->getName());
            }
        } finally {
            $scope->detach();
            $provider->shutdown();
        }
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertPortableActivityFailureReplay(array $fixture): void
    {
        $state = (new WorkflowReplayer())->replayPortableExport(
            $fixture['portable_export'],
            TestPortableActivityCausesWorkflow::class,
            'published-sdk-replay-fixture',
        );

        self::assertNull($state->current);
        self::assertInstanceOf(TestPortableActivityCausesWorkflow::class, $state->workflow);
        self::assertSame($fixture['expected']['result'], $state->workflow->result);
        $terminal = collect($fixture['history'])->firstWhere('event_type', 'ActivityFailed');
        $expected = $terminal['payload']['exception'];
        $expected['non_retryable'] = $terminal['payload']['non_retryable'];
        self::assertEquals($expected, array_intersect_key($state->workflow->failure, $expected));
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertHistoryPayloadContract(array $fixture): void
    {
        foreach ($fixture['history'] ?? [] as $event) {
            $this->assertIsArray($event);
            $this->assertIsString($event['event_type'] ?? null);
            $this->assertIsArray($event['payload'] ?? null);

            HistoryEventPayloadContract::assertKnownPayloadKeys(
                HistoryEventType::from($event['event_type']),
                $event['payload'],
            );
        }
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertParallelChildReplayPrefix(array $fixture, WorkflowStep $completed): void
    {
        $workflow = $fixture['workflow'];
        $partialHistory = array_slice($fixture['history'], 0, -1);
        $waiting = WorkflowFiberRunner::forClass(
            $workflow['type'],
            'regression-corpus-parallel-child-prefix',
            'regression-corpus-run-parallel-child-prefix',
            $workflow['arguments'],
            $workflow['payload_codec'],
            $partialHistory,
        )->step();

        $this->assertFalse($waiting->completed);
        $this->assertSame([], $waiting->commands);
        $this->assertTrue($completed->completed);
        $this->assertCount(1, $completed->commands);
        $this->assertSame('complete_workflow', $completed->commands[0]['type']);
        $this->assertSame($fixture['expected']['result'], $completed->result);
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertParallelChildSequenceEra(array $fixture): void
    {
        $scheduledEvents = array_values(array_filter(
            $fixture['history'],
            static fn (array $event): bool => ($event['event_type'] ?? null) === 'ChildWorkflowScheduled',
        ));
        $completionEvents = array_values(array_filter(
            $fixture['history'],
            static fn (array $event): bool => ($event['event_type'] ?? null) === 'ChildRunCompleted',
        ));
        $expected = match ($fixture['id']) {
            'parallel-child-group-final-sibling-release' => [
                'scheduled' => [3, 4],
                'completed' => [4, 3],
                'base' => 3,
            ],
            'parallel-child-group-durable-command-sequence' => [
                'scheduled' => [1, 2],
                'completed' => [2, 1],
                'base' => 1,
            ],
        };

        $this->assertSame([2, 3], array_column($scheduledEvents, 'sequence'));
        $this->assertSame($expected['scheduled'], array_column(
            array_column($scheduledEvents, 'payload'),
            'sequence',
        ));
        $this->assertSame([$expected['base'], $expected['base']], array_column(
            array_column($scheduledEvents, 'payload'),
            'parallel_group_base_sequence',
        ));
        $this->assertSame($expected['completed'], array_column(
            array_column($completionEvents, 'payload'),
            'sequence',
        ));
    }

    /**
     * @param array<string, mixed> $fixture
     */
    private function assertDurableSelectionMarkerAuthority(array $fixture, WorkflowStep $completed): void
    {
        $workflow = $fixture['workflow'];
        $historyWithoutMarker = array_values(array_filter(
            $fixture['history'],
            static fn (array $event): bool => ($event['event_type'] ?? null) !== 'SelectionResolved',
        ));
        $waiting = WorkflowFiberRunner::forClass(
            $workflow['type'],
            'regression-corpus-selection-without-marker',
            'regression-corpus-run-selection-without-marker',
            $workflow['arguments'],
            $workflow['payload_codec'],
            $historyWithoutMarker,
        )->step();

        $this->assertFalse($waiting->completed);
        $this->assertSame([], $waiting->commands);
        $this->assertTrue($completed->completed);
        $this->assertSame('fast', $completed->result['winner'] ?? null);
        $this->assertSame('01j00000000000000000000009', $completed->result['winner_identity'] ?? null);
        $this->assertSame('winner-value', $completed->result['winner_value'] ?? null);
        $this->assertSame('loser-value', $completed->result['slow'] ?? null);
    }

    /**
     * @param array<string, mixed> $expected
     */
    private function assertStepMatches(array $expected, WorkflowStep $actual, string $context): void
    {
        $this->assertSame($expected['completed'], $actual->completed, "{$context} completion mismatch.");
        $this->assertSame($expected['result'], $actual->result, "{$context} result mismatch.");
        $this->assertCount(count($expected['commands']), $actual->commands, "{$context} command count mismatch.");

        foreach ($expected['commands'] as $index => $expectedCommand) {
            $this->assertArrayContains($expectedCommand, $actual->commands[$index], "{$context} command {$index}");
        }
    }

    /**
     * @param array<string, mixed> $fixture
     * @param list<array<string, mixed>> $history
     */
    private function replayStep(array $fixture, array $history, string $id): WorkflowStep
    {
        $workflow = $fixture['workflow'];

        return WorkflowFiberRunner::forClass(
            $workflow['type'],
            "regression-corpus-{$id}",
            "regression-corpus-run-{$id}",
            $workflow['arguments'],
            $workflow['payload_codec'],
            $history,
        )->step();
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $actual
     */
    private function assertArrayContains(array $expected, array $actual, string $context): void
    {
        foreach ($expected as $key => $expectedValue) {
            $this->assertArrayHasKey($key, $actual, "{$context} is missing [{$key}].");

            if (is_array($expectedValue) && is_array($actual[$key])) {
                $this->assertArrayContains($expectedValue, $actual[$key], "{$context}.{$key}");
                continue;
            }

            $this->assertSame($expectedValue, $actual[$key], "{$context}.{$key} mismatch.");
        }
    }
}

final class ReplayBudgetHistoryEvent extends WorkflowHistoryEvent
{
    public static int $startedPayloadReads = 0;

    public function getAttribute($key): mixed
    {
        if ($key === 'payload' && parent::getAttribute('event_type') === HistoryEventType::WorkflowStarted) {
            ++self::$startedPayloadReads;
        }

        return parent::getAttribute($key);
    }
}
