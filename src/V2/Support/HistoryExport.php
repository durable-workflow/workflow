<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Carbon\CarbonInterface;
use Closure;
use InvalidArgumentException;
use LogicException;
use Throwable;
use Workflow\Serializers\Avro;
use Workflow\Serializers\AvroValueJsonProjection;
use Workflow\Serializers\CodecRegistry;
use Workflow\V2\Contracts\HistoryExportRedactor;
use Workflow\V2\Enums\ActivityStatus;
use Workflow\V2\Enums\CommandStatus;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowHistoryEvent;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowRunSummary;
use Workflow\V2\Models\WorkflowSignal;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Models\WorkflowUpdate;

/**
 * Builds the v2 workflow history-export bundle.
 *
 * The schema id `durable-workflow.v2.history-export` identifies the v2
 * prerelease export family. Its structural version advances when a
 * prerelease bundle adds required reconstruction authority; consumers must
 * match the exact version because compatibility with earlier prerelease
 * shapes is not implied.
 */
final class HistoryExport
{
    public const SCHEMA = 'durable-workflow.v2.history-export';

    public const SCHEMA_VERSION = 2;

    public const TRACKED_SCHEMA_VERSION = 3;

    private const INTEGRITY_CANONICALIZATION = 'json-recursive-ksort-v1';

    /**
     * @return array<string, mixed>
     */
    public static function forRun(
        WorkflowRun $run,
        ?CarbonInterface $exportedAt = null,
        HistoryExportRedactor|callable|null $redactor = null,
        int $schemaVersion = self::SCHEMA_VERSION,
    ): array {
        if ($schemaVersion === self::TRACKED_SCHEMA_VERSION && $run->exists) {
            return $run->getConnection()
                ->transaction(static function () use ($run, $exportedAt, $redactor): array {
                    $locked = $run->newModelQuery()
                        ->whereKey($run->getKey())
                        ->lockForUpdate()
                        ->firstOrFail();
                    if (! WorkflowTaskTurns::tracking($locked)) {
                        throw new LogicException('History format 3 requires a tracked workflow run.');
                    }

                    return self::build($locked, $exportedAt, $redactor, WorkflowTaskTurns::exportProjection($locked));
                });
        }
        if ($schemaVersion !== self::SCHEMA_VERSION) {
            throw new LogicException('The requested history export format is unavailable for this run.');
        }
        $trackingRun = $run;
        if ($run->exists && ! array_key_exists(WorkflowTaskTurns::TRACKING_COLUMN, $run->getAttributes())) {
            // Read the persisted row without loading relations or naming a column
            // that might be absent before the turn ledger migration.
            $trackingRun = $run->newModelQuery()
                ->useWritePdo()
                ->whereKey($run->getKey())
                ->firstOrFail();
        }
        if (WorkflowTaskTurns::tracking($trackingRun)) {
            throw new LogicException(
                'Exporting a tracked workflow requires a history format that includes task turns.'
            );
        }

        return self::build($run, $exportedAt, $redactor);
    }

    /**
     * @param array<string, mixed>|null $projection
     * @return array<string, mixed>
     */
    private static function build(
        WorkflowRun $run,
        ?CarbonInterface $exportedAt,
        HistoryExportRedactor|callable|null $redactor,
        ?array $projection = null,
    ): array {
        $exportedAt ??= now();
        $sourceNode = RoleTopologySnapshot::currentNode();

        $run->loadMissing([
            'instance.runs.summary',
            'summary',
            'commands',
            'signals',
            'updates',
            'tasks',
            'activityExecutions.attempts',
            'timers',
            'failures',
            'historyEvents',
            'timerEntries',
            'parentLinks',
            'childLinks',
        ]);

        RunInstanceMetadata::detachForeign($run);
        RunCommandContract::forRun($run);

        $summary = $run->summary;
        $selectedRun = SelectedRunSnapshot::forRun($run);
        $currentRunResolution = $selectedRun['current_run'];
        $currentRun = $currentRunResolution['run'];
        $waitSnapshot = $selectedRun['waits'];
        $timelineSnapshot = $selectedRun['timeline'];
        $timerSnapshot = $selectedRun['timers'];
        $lineageSnapshot = $selectedRun['lineage'];
        $typedMemos = $run->typedMemos();

        $bundle = [
            'schema' => self::SCHEMA,
            'schema_version' => $projection === null ? self::SCHEMA_VERSION : self::TRACKED_SCHEMA_VERSION,
            'exported_at' => self::timestamp($exportedAt),
            'dedupe_key' => self::dedupeKey($run),
            // Retention cleanup deletes a pruned run's history, so its export
            // never claims to be complete.
            'history_complete' => $run->status->isTerminal() && $run->details_pruned_at === null,
            'workflow' => [
                'instance_id' => $run->workflow_instance_id,
                'run_id' => $run->id,
                'run_number' => $run->run_number,
                'is_current_run' => $currentRun?->id === $run->id,
                'current_run_id' => $currentRun?->id,
                'current_run_source' => $currentRunResolution['source'],
                'workflow_type' => $run->workflow_type,
                'workflow_class' => $run->workflow_class,
                'source_runtime' => $sourceNode['shape'],
                'source_process_class' => $sourceNode['process_class'],
                'business_key' => $summary?->business_key ?? $run->business_key ?? $run->instance?->business_key,
                'visibility_labels' => $summary?->visibility_labels ?? $run->visibility_labels ?? $run->instance?->visibility_labels ?? [],
                'memo' => AvroValueJsonProjection::project($typedMemos),
                'memo_payload' => MemoPayload::mapEnvelope($typedMemos),
                'search_attributes' => self::resolveSearchAttributes($run, $summary),
                'status' => $run->status->value,
                'status_bucket' => $run->status->statusBucket()
->value,
                'closed_reason' => $summary?->closed_reason ?? $run->closed_reason,
                'archived_at' => self::timestamp($summary?->archived_at ?? $run->archived_at),
                'archive_command_id' => $summary?->archive_command_id ?? $run->archive_command_id,
                'archive_reason' => $summary?->archive_reason ?? $run->archive_reason,
                'compatibility' => $run->compatibility,
                'connection' => $run->connection,
                'queue' => $run->queue,
                'last_history_sequence' => $run->last_history_sequence,
                'started_at' => self::timestamp($summary?->started_at ?? $run->started_at),
                'closed_at' => self::timestamp($summary?->closed_at ?? $run->closed_at),
                'last_progress_at' => self::timestamp($run->last_progress_at),
                'details_state' => $run->details_pruned_at === null ? 'retained' : 'pruned',
                'details_pruned_at' => self::timestamp($run->details_pruned_at),
            ],
            'payloads' => [
                'codec' => $run->payload_codec ?? CodecRegistry::defaultCodec(),
                'arguments' => [
                    'available' => $run->arguments !== null,
                    'data' => self::payloadValue($run->arguments),
                ],
                'output' => [
                    'available' => $run->output !== null,
                    'codec' => $run->output !== null ? $run->outputPayloadCodec() : null,
                    'data' => self::payloadValue($run->output),
                ],
            ],
            'summary' => self::summary($summary),
            'selected_run' => [
                'waits_projection_source' => $waitSnapshot['source'],
                'timeline_projection_source' => $timelineSnapshot['source'],
                'timers_projection_source' => $timerSnapshot['source'],
                'timers_projection_rebuild_reasons' => $timerSnapshot['rebuild_reasons'],
                'lineage_projection_source' => $lineageSnapshot['source'],
            ],
            'history_events' => $run->historyEvents
                ->map(static fn (WorkflowHistoryEvent $event): array => self::historyEvent($event))
                ->values()
                ->all(),
            'waits' => $waitSnapshot['waits'],
            'timeline' => $timelineSnapshot['timeline'],
            'linked_intakes_scope' => 'selected_run',
            'linked_intakes' => RunLinkedIntakeView::forRun($run),
            'commands' => $run->commands
                ->map(static fn (WorkflowCommand $command): array => self::command($command))
                ->values()
                ->all(),
            'signals' => $run->signals
                ->map(static fn (WorkflowSignal $signal): array => self::signal($signal))
                ->values()
                ->all(),
            'updates' => $run->updates
                ->map(static fn (WorkflowUpdate $update): array => self::update($update))
                ->values()
                ->all(),
            'tasks' => $run->tasks
                ->map(static fn (WorkflowTask $task): array => self::task($task))
                ->values()
                ->all(),
            'activities' => collect(self::activitySnapshots($run))
                ->map(static fn (array $activity): array => self::activity($activity))
                ->values()
                ->all(),
            'timers' => collect($timerSnapshot['timers'])
                ->map(static fn (array $timer): array => self::timer($timer))
                ->values()
                ->all(),
            'failures' => collect(FailureSnapshots::forRun($run))
                ->map(static fn (array $failure): array => self::failure($failure))
                ->values()
                ->all(),
            'links' => [
                'projection_source' => $lineageSnapshot['source'],
                'parents' => self::parentLinks($run, $lineageSnapshot['parents']),
                'children' => self::childLinks($run, $lineageSnapshot['continued_workflows']),
            ],
        ];

        if ($projection !== null) {
            $bundle += $projection;
            $turnData = [$projection['workflow_task_turns'], $projection['workflow_task_turn_inputs']];
            if (isset($projection['workflow_task_open_turn'])) {
                $turnData[] = self::canonicalOpenTurn($projection['workflow_task_open_turn']);
            }
            $bundle['dedupe_key'] .= ':turns:' . hash('sha256', self::canonicalJson($turnData));
        }

        $bundle = self::withRedaction($bundle, $run, $redactor);
        $bundle['codec_schemas'] = self::collectCodecSchemas($bundle);
        $bundle['payload_manifest'] = self::payloadManifest($bundle);

        return self::withIntegrity($bundle);
    }

    /**
     * Collect the well-known wire schemas needed to decode the payloads in
     * this bundle offline.
     *
     * For Avro: embeds the immutable Value schema keyed by its CRC-64-AVRO
     * fingerprint. Consumers can decode the standard single-object frame
     * without a network schema lookup.
     *
     * The map is empty when a legacy internal import lacks writer-schema metadata.
     *
     * @param  array<string, mixed>  $bundle
     * @return array<string, mixed>
     */
    private static function collectCodecSchemas(array $bundle): array
    {
        $schemas = [];

        if (self::bundleUsesCodec($bundle, 'avro')) {
            $schemas['avro'] = [
                'encoding' => 'base64-avro-single-object',
                'framing' => 'single_object',
                'magic_hex' => 'c301',
                'current_fingerprint' => Avro::valueSchemaFingerprint(),
                'writer_schemas' => [
                    Avro::valueSchemaFingerprint() => [
                        'schema' => Avro::valueSchemaJson(),
                        'fingerprint' => 'crc64-avro:' . Avro::valueSchemaFingerprint(),
                    ],
                ],
            ];
        }

        return $schemas;
    }

    /**
     * @param  array<string, mixed>  $bundle
     * @return array{version: int, entries: list<array<string, mixed>>}
     */
    private static function payloadManifest(array $bundle): array
    {
        $entries = [];
        $redactedPaths = self::redactionPaths($bundle);
        $runCodec = self::stringValue($bundle['payloads']['codec'] ?? null) ?? CodecRegistry::defaultCodec();
        $outputCodec = self::stringValue($bundle['payloads']['output']['codec'] ?? null) ?? $runCodec;

        self::addPayloadManifestEntry(
            $entries,
            'workflow.memo_payload',
            MemoPayload::CODEC,
            $bundle['workflow']['memo_payload'] ?? null,
            self::payloadAvailable($bundle['workflow']['memo_payload'] ?? null),
            $redactedPaths,
        );

        self::addPayloadManifestEntry(
            $entries,
            'payloads.arguments.data',
            $runCodec,
            $bundle['payloads']['arguments']['data'] ?? null,
            (bool) ($bundle['payloads']['arguments']['available'] ?? false),
            $redactedPaths,
        );
        self::addPayloadManifestEntry(
            $entries,
            'payloads.output.data',
            $outputCodec,
            $bundle['payloads']['output']['data'] ?? null,
            (bool) ($bundle['payloads']['output']['available'] ?? false),
            $redactedPaths,
        );

        foreach (self::arrayValue($bundle['history_events'] ?? null) as $index => $event) {
            if (! is_array($event) || ! is_array($event['payload'] ?? null)) {
                continue;
            }

            $eventType = self::stringValue($event['type'] ?? null);

            if (! in_array($eventType, [
                HistoryEventType::WorkflowCompleted->value,
                HistoryEventType::ChildRunCompleted->value,
            ], true)) {
                continue;
            }

            $payload = $event['payload'];
            $codec = self::stringValue($payload['payload_codec'] ?? null)
                ?? ($eventType === HistoryEventType::WorkflowCompleted->value ? $outputCodec : null);
            $fields = $eventType === HistoryEventType::ChildRunCompleted->value
                ? ['output', 'result']
                : ['output'];

            foreach ($fields as $field) {
                self::addPayloadManifestEntry(
                    $entries,
                    "history_events.{$index}.payload.{$field}",
                    $codec,
                    $payload[$field] ?? null,
                    self::payloadAvailable($payload[$field] ?? null),
                    $redactedPaths,
                );
            }
        }

        foreach (self::arrayValue($bundle['commands'] ?? null) as $index => $command) {
            if (! is_array($command)) {
                continue;
            }

            self::addPayloadManifestEntry(
                $entries,
                "commands.{$index}.payload",
                self::stringValue($command['payload_codec'] ?? null),
                $command['payload'] ?? null,
                self::payloadAvailable($command['payload'] ?? null),
                $redactedPaths,
            );
        }

        foreach (self::arrayValue($bundle['signals'] ?? null) as $index => $signal) {
            if (! is_array($signal)) {
                continue;
            }

            self::addPayloadManifestEntry(
                $entries,
                "signals.{$index}.arguments",
                self::stringValue($signal['payload_codec'] ?? null),
                $signal['arguments'] ?? null,
                self::payloadAvailable($signal['arguments'] ?? null),
                $redactedPaths,
            );
        }

        foreach (self::arrayValue($bundle['updates'] ?? null) as $index => $update) {
            if (! is_array($update)) {
                continue;
            }

            $codec = self::stringValue($update['payload_codec'] ?? null);

            foreach (['arguments', 'result'] as $field) {
                self::addPayloadManifestEntry(
                    $entries,
                    "updates.{$index}.{$field}",
                    $codec,
                    $update[$field] ?? null,
                    self::payloadAvailable($update[$field] ?? null),
                    $redactedPaths,
                );
            }
        }

        foreach (self::arrayValue($bundle['activities'] ?? null) as $index => $activity) {
            if (! is_array($activity)) {
                continue;
            }

            $codec = self::stringValue($activity['payload_codec'] ?? null) ?? $runCodec;

            foreach (['arguments', 'result'] as $field) {
                self::addPayloadManifestEntry(
                    $entries,
                    "activities.{$index}.{$field}",
                    $codec,
                    $activity[$field] ?? null,
                    self::payloadAvailable($activity[$field] ?? null),
                    $redactedPaths,
                );
            }
        }

        return [
            'version' => 1,
            'entries' => $entries,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @param  list<string>  $redactedPaths
     */
    private static function addPayloadManifestEntry(
        array &$entries,
        string $path,
        ?string $codec,
        mixed $payload,
        bool $available,
        array $redactedPaths,
    ): void {
        $codec = self::stringValue($codec) ?? CodecRegistry::defaultCodec();
        $redacted = false;

        foreach ($redactedPaths as $redactedPath) {
            if ($path === $redactedPath || str_starts_with($path, $redactedPath . '.')) {
                $redacted = true;

                break;
            }
        }
        $entry = [
            'path' => $path,
            'codec' => $codec,
            'available' => $available,
            'redacted' => $redacted,
            'encoding' => self::payloadEncoding($codec),
            'avro_framing' => null,
            'avro_prefix_hex' => null,
            'writer_schema' => null,
            'writer_schema_fingerprint' => null,
            'diagnostic' => null,
        ];

        if ($redacted) {
            $entry['diagnostic'] = 'payload_redacted';
            $entries[] = $entry;

            return;
        }

        if (! $available) {
            $entry['diagnostic'] = 'payload_unavailable';
            $entries[] = $entry;

            return;
        }

        $externalEnvelope = self::externalStorageEnvelope($payload);

        if ($externalEnvelope !== null) {
            $codec = self::stringValue($externalEnvelope['codec'] ?? null) ?? $codec;
            $entry['codec'] = $codec;
            $entry['encoding'] = 'external-storage-reference';
            $entry['diagnostic'] = 'external_storage_reference';
            $entries[] = $entry;

            return;
        }

        $payload = self::payloadBlob($payload);

        if ($payload === null) {
            $entry['diagnostic'] = 'payload_missing';
            $entries[] = $entry;

            return;
        }

        if ($codec === 'avro') {
            $metadata = Avro::payloadMetadata($payload);
            $entry['avro_framing'] = $metadata['framing'];
            $entry['avro_prefix_hex'] = $metadata['prefix_hex'];
            $entry['writer_schema'] = $metadata['writer_schema'];
            $entry['writer_schema_fingerprint'] = $metadata['writer_schema_fingerprint'];
            $entry['diagnostic'] = $metadata['diagnostic'];
        }

        $entries[] = $entry;
    }

    private static function payloadEncoding(string $codec): string
    {
        return match ($codec) {
            'avro' => 'base64-avro-single-object',
            'workflow-serializer-y', 'Workflow\\Serializers\\Y' => 'php-serialized-escaped',
            'workflow-serializer-base64', 'Workflow\\Serializers\\Base64' => 'php-serialized-base64',
            default => 'opaque-string',
        };
    }

    private static function payloadAvailable(mixed $payload): bool
    {
        return self::payloadBlob($payload) !== null || self::externalStorageEnvelope($payload) !== null;
    }

    private static function payloadValue(mixed $payload): mixed
    {
        $externalEnvelope = self::externalStorageEnvelope($payload);

        if ($externalEnvelope !== null) {
            return $externalEnvelope;
        }

        if (self::payloadBlob($payload) !== null) {
            return $payload;
        }

        return null;
    }

    private static function normalizeStoredPayloadReferences(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && ExternalPayloads::isStoredReference($value)) {
            return ExternalPayloads::storedEnvelope($value);
        }

        if (! is_array($value)) {
            return $value;
        }

        $normalized = [];

        foreach ($value as $key => $nested) {
            $normalized[$key] = self::normalizeStoredPayloadReferences($nested);
        }

        return $normalized;
    }

    private static function payloadBlob(mixed $payload): ?string
    {
        if (is_string($payload) && $payload !== '') {
            if (ExternalPayloads::isStoredReference($payload)) {
                return null;
            }

            return $payload;
        }

        if (is_array($payload) && isset($payload['blob']) && is_string($payload['blob']) && $payload['blob'] !== '') {
            return $payload['blob'];
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function externalStorageEnvelope(mixed $payload): ?array
    {
        if (is_string($payload) && $payload !== '') {
            return ExternalPayloads::storedEnvelope($payload);
        }

        if (! is_array($payload) || ! isset($payload['external_storage']) || ! is_array($payload['external_storage'])) {
            return null;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $bundle
     * @return list<string>
     */
    private static function redactionPaths(array $bundle): array
    {
        return array_values(array_filter(
            self::arrayValue($bundle['redaction']['paths'] ?? null),
            static fn (mixed $path): bool => is_string($path) && $path !== '',
        ));
    }

    /**
     * @return list<mixed>
     */
    private static function arrayValue(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function resolveSearchAttributes(WorkflowRun $run, ?WorkflowRunSummary $summary): array
    {
        return $summary !== null
            ? $summary->getTypedSearchAttributes()
            : $run->typedSearchAttributes();
    }

    /**
     * @param  array<string, mixed>  $bundle
     */
    private static function bundleUsesCodec(array $bundle, string $codec): bool
    {
        $payloadsCodec = $bundle['payloads']['codec'] ?? null;
        if ($payloadsCodec === $codec) {
            return true;
        }

        if (($bundle['payloads']['output']['codec'] ?? null) === $codec) {
            return true;
        }

        foreach (self::arrayValue($bundle['history_events'] ?? null) as $event) {
            if (is_array($event)
                && is_array($event['payload'] ?? null)
                && ($event['payload']['payload_codec'] ?? null) === $codec
            ) {
                return true;
            }
        }

        foreach (['commands', 'updates', 'signals', 'tasks', 'activities'] as $section) {
            if (! isset($bundle[$section]) || ! is_array($bundle[$section])) {
                continue;
            }

            foreach ($bundle[$section] as $row) {
                if (is_array($row) && ($row['payload_codec'] ?? null) === $codec) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $bundle
     *
     * @return array<string, mixed>
     */
    private static function withIntegrity(array $bundle): array
    {
        unset($bundle['integrity']);

        $unsigned = $bundle;
        if (isset($unsigned['workflow_task_open_turn'])) {
            $unsigned['workflow_task_open_turn'] = self::canonicalOpenTurn($unsigned['workflow_task_open_turn']);
        }
        $canonicalJson = self::canonicalJson($unsigned);
        $signingKey = self::signingKey();

        $bundle['integrity'] = [
            'canonicalization' => self::INTEGRITY_CANONICALIZATION,
            'checksum_algorithm' => 'sha256',
            'checksum' => hash('sha256', $canonicalJson),
            'signature_algorithm' => $signingKey === null ? null : 'hmac-sha256',
            'signature' => $signingKey === null ? null : hash_hmac('sha256', $canonicalJson, $signingKey),
            'key_id' => $signingKey === null ? null : self::signingKeyId(),
        ];

        return $bundle;
    }

    /**
     * The portable digest uses the same associative decoding as the offline verifier.
     * The emitted patch state remains a JSON object, including when empty.
     *
     * @param array<string, mixed> $openTurn
     * @return array<string, mixed>
     */
    private static function canonicalOpenTurn(array $openTurn): array
    {
        $openTurn['staged_patch_states'] = (array) $openTurn['staged_patch_states'];

        return $openTurn;
    }

    /**
     * @param array<string, mixed> $bundle
     *
     * @return array<string, mixed>
     */
    private static function withRedaction(
        array $bundle,
        WorkflowRun $run,
        HistoryExportRedactor|callable|null $redactor,
    ): array {
        $resolvedRedactor = self::resolveRedactor($redactor);

        if ($resolvedRedactor === null) {
            $bundle['redaction'] = [
                'applied' => false,
                'policy' => null,
                'paths' => [],
            ];

            return $bundle;
        }

        $paths = [];
        $callback = $resolvedRedactor['callback'];

        if (isset($bundle['workflow']) && is_array($bundle['workflow'])) {
            self::redactField(
                $bundle['workflow'],
                'memo',
                $callback,
                self::redactionContext($run, 'workflow.memo', 'memo_projection'),
                $paths,
            );
            self::redactField(
                $bundle['workflow'],
                'memo_payload',
                $callback,
                self::redactionContext($run, 'workflow.memo_payload', 'memo_payload'),
                $paths,
            );
        }

        if (isset($bundle['payloads']['arguments']) && is_array($bundle['payloads']['arguments'])) {
            self::redactField(
                $bundle['payloads']['arguments'],
                'data',
                $callback,
                self::redactionContext($run, 'payloads.arguments.data', 'workflow_payload', [
                    'field' => 'arguments',
                ]),
                $paths,
            );
        }

        if (isset($bundle['payloads']['output']) && is_array($bundle['payloads']['output'])) {
            self::redactField(
                $bundle['payloads']['output'],
                'data',
                $callback,
                self::redactionContext($run, 'payloads.output.data', 'workflow_payload', [
                    'field' => 'output',
                ]),
                $paths,
            );
        }

        if (isset($bundle['history_events']) && is_array($bundle['history_events'])) {
            foreach ($bundle['history_events'] as $index => &$event) {
                if (! is_array($event)) {
                    continue;
                }

                self::redactField(
                    $event,
                    'payload',
                    $callback,
                    self::redactionContext($run, "history_events.{$index}.payload", 'history_event', [
                        'history_event_id' => $event['id'] ?? null,
                        'history_event_type' => $event['type'] ?? null,
                        'sequence' => $event['sequence'] ?? null,
                    ]),
                    $paths,
                );
            }

            unset($event);
        }

        if (isset($bundle['timeline']) && is_array($bundle['timeline'])) {
            foreach ($bundle['timeline'] as $index => &$entry) {
                if (! is_array($entry)) {
                    continue;
                }

                if (isset($entry['command']) && is_array($entry['command'])) {
                    self::redactField(
                        $entry['command'],
                        'payload',
                        $callback,
                        self::redactionContext($run, "timeline.{$index}.command.payload", 'command_payload', [
                            'history_event_id' => $entry['id'] ?? null,
                            'history_event_type' => $entry['type'] ?? null,
                            'command_id' => $entry['command']['id'] ?? null,
                            'command_type' => $entry['command']['type'] ?? null,
                            'sequence' => $entry['sequence'] ?? null,
                        ]),
                        $paths,
                    );

                    self::redactField(
                        $entry['command'],
                        'context',
                        $callback,
                        self::redactionContext($run, "timeline.{$index}.command.context", 'command_context', [
                            'history_event_id' => $entry['id'] ?? null,
                            'history_event_type' => $entry['type'] ?? null,
                            'command_id' => $entry['command']['id'] ?? null,
                            'command_type' => $entry['command']['type'] ?? null,
                            'sequence' => $entry['sequence'] ?? null,
                        ]),
                        $paths,
                    );
                }

                if (isset($entry['failure']) && is_array($entry['failure'])) {
                    foreach (['message', 'file'] as $field) {
                        self::redactField(
                            $entry['failure'],
                            $field,
                            $callback,
                            self::redactionContext(
                                $run,
                                "timeline.{$index}.failure.{$field}",
                                'failure_diagnostic',
                                [
                                    'history_event_id' => $entry['id'] ?? null,
                                    'history_event_type' => $entry['type'] ?? null,
                                    'failure_id' => $entry['failure']['id'] ?? null,
                                    'source_kind' => $entry['failure']['source_kind'] ?? null,
                                    'source_id' => $entry['failure']['source_id'] ?? null,
                                    'field' => $field,
                                ],
                            ),
                            $paths,
                        );
                    }
                }
            }

            unset($entry);
        }

        if (isset($bundle['commands']) && is_array($bundle['commands'])) {
            foreach ($bundle['commands'] as $index => &$command) {
                if (! is_array($command)) {
                    continue;
                }

                self::redactField(
                    $command,
                    'payload',
                    $callback,
                    self::redactionContext($run, "commands.{$index}.payload", 'command_payload', [
                        'command_id' => $command['id'] ?? null,
                        'command_type' => $command['type'] ?? null,
                        'sequence' => $command['sequence'] ?? null,
                    ]),
                    $paths,
                );

                self::redactField(
                    $command,
                    'context',
                    $callback,
                    self::redactionContext($run, "commands.{$index}.context", 'command_context', [
                        'command_id' => $command['id'] ?? null,
                        'command_type' => $command['type'] ?? null,
                        'sequence' => $command['sequence'] ?? null,
                    ]),
                    $paths,
                );

                self::redactField(
                    $command,
                    'reason',
                    $callback,
                    self::redactionContext($run, "commands.{$index}.reason", 'command_reason', [
                        'command_id' => $command['id'] ?? null,
                        'command_type' => $command['type'] ?? null,
                        'sequence' => $command['sequence'] ?? null,
                    ]),
                    $paths,
                );
            }

            unset($command);
        }

        if (isset($bundle['updates']) && is_array($bundle['updates'])) {
            foreach ($bundle['updates'] as $index => &$update) {
                if (! is_array($update)) {
                    continue;
                }

                foreach (['arguments', 'result'] as $field) {
                    self::redactField(
                        $update,
                        $field,
                        $callback,
                        self::redactionContext($run, "updates.{$index}.{$field}", 'update_payload', [
                            'update_id' => $update['id'] ?? null,
                            'update_name' => $update['name'] ?? null,
                            'field' => $field,
                        ]),
                        $paths,
                    );
                }
            }

            unset($update);
        }

        if (isset($bundle['signals']) && is_array($bundle['signals'])) {
            foreach ($bundle['signals'] as $index => &$signal) {
                if (! is_array($signal)) {
                    continue;
                }

                self::redactField(
                    $signal,
                    'arguments',
                    $callback,
                    self::redactionContext($run, "signals.{$index}.arguments", 'signal_payload', [
                        'signal_id' => $signal['id'] ?? null,
                        'signal_name' => $signal['name'] ?? null,
                    ]),
                    $paths,
                );
            }

            unset($signal);
        }

        if (isset($bundle['tasks']) && is_array($bundle['tasks'])) {
            foreach ($bundle['tasks'] as $index => &$task) {
                if (! is_array($task)) {
                    continue;
                }

                self::redactField(
                    $task,
                    'payload',
                    $callback,
                    self::redactionContext($run, "tasks.{$index}.payload", 'task_payload', [
                        'task_id' => $task['id'] ?? null,
                        'task_type' => $task['type'] ?? null,
                    ]),
                    $paths,
                );
            }

            unset($task);
        }

        if (isset($bundle['activities']) && is_array($bundle['activities'])) {
            foreach ($bundle['activities'] as $index => &$activity) {
                if (! is_array($activity)) {
                    continue;
                }

                foreach (['arguments', 'result'] as $field) {
                    self::redactField(
                        $activity,
                        $field,
                        $callback,
                        self::redactionContext($run, "activities.{$index}.{$field}", 'activity_payload', [
                            'activity_execution_id' => $activity['id'] ?? null,
                            'activity_type' => $activity['activity_type'] ?? null,
                            'field' => $field,
                        ]),
                        $paths,
                    );
                }
            }

            unset($activity);
        }

        if (isset($bundle['failures']) && is_array($bundle['failures'])) {
            foreach ($bundle['failures'] as $index => &$failure) {
                if (! is_array($failure)) {
                    continue;
                }

                foreach (['message', 'file', 'trace_preview'] as $field) {
                    self::redactField(
                        $failure,
                        $field,
                        $callback,
                        self::redactionContext($run, "failures.{$index}.{$field}", 'failure_diagnostic', [
                            'failure_id' => $failure['id'] ?? null,
                            'source_kind' => $failure['source_kind'] ?? null,
                            'source_id' => $failure['source_id'] ?? null,
                            'field' => $field,
                        ]),
                        $paths,
                    );
                }
            }

            unset($failure);
        }

        $bundle['redaction'] = [
            'applied' => true,
            'policy' => $resolvedRedactor['policy'],
            'paths' => array_values(array_unique($paths)),
        ];

        return $bundle;
    }

    /**
     * @return array{callback: callable(mixed, array<string, mixed>): mixed, policy: string}|null
     */
    private static function resolveRedactor(HistoryExportRedactor|callable|null $redactor): ?array
    {
        $configured = $redactor ?? config('workflows.v2.history_export.redactor');

        if ($configured === null || $configured === false || $configured === '') {
            return null;
        }

        if (is_string($configured) && class_exists($configured)) {
            $configured = app($configured);
        }

        if ($configured instanceof HistoryExportRedactor) {
            return [
                'callback' => static fn (mixed $value, array $context): mixed => $configured->redact($value, $context),
                'policy' => $configured::class,
            ];
        }

        if (is_callable($configured)) {
            return [
                'callback' => $configured,
                'policy' => self::redactorName($configured),
            ];
        }

        throw new InvalidArgumentException(
            'Configured workflow v2 history export redactor must implement '
            . HistoryExportRedactor::class
            . ' or be callable.',
        );
    }

    /**
     * @param array<string, mixed> $target
     * @param callable(mixed, array<string, mixed>): mixed $redactor
     * @param array<string, mixed> $context
     * @param list<string> $paths
     */
    private static function redactField(
        array &$target,
        string $field,
        callable $redactor,
        array $context,
        array &$paths,
    ): void {
        if (! array_key_exists($field, $target)) {
            return;
        }

        $target[$field] = self::redactValue($target[$field], $redactor, $context);
        $paths[] = (string) $context['path'];
    }

    /**
     * @param callable(mixed, array<string, mixed>): mixed $redactor
     * @param array<string, mixed> $context
     */
    private static function redactValue(mixed $value, callable $redactor, array $context): mixed
    {
        try {
            return $redactor($value, $context);
        } catch (Throwable $exception) {
            throw new LogicException(
                sprintf(
                    'Workflow v2 history export redactor failed for [%s]: %s',
                    $context['path'] ?? 'unknown',
                    $exception->getMessage(),
                ),
                previous: $exception,
            );
        }
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private static function redactionContext(WorkflowRun $run, string $path, string $category, array $extra = []): array
    {
        return array_merge([
            'path' => $path,
            'category' => $category,
            'workflow_instance_id' => $run->workflow_instance_id,
            'workflow_run_id' => $run->id,
            'workflow_type' => $run->workflow_type,
        ], $extra);
    }

    private static function redactorName(callable $redactor): string
    {
        if ($redactor instanceof Closure) {
            return 'closure';
        }

        if (is_array($redactor)) {
            $target = $redactor[0] ?? null;
            $method = $redactor[1] ?? '__invoke';
            $targetName = is_object($target)
                ? $target::class
                : (is_string($target) ? $target : 'callable');

            return $targetName . '::' . (is_string($method) ? $method : '__invoke');
        }

        if (is_object($redactor)) {
            return $redactor::class;
        }

        if (is_string($redactor)) {
            return $redactor;
        }

        return 'callable';
    }

    private static function canonicalJson(mixed $value): string
    {
        $json = json_encode(
            self::canonicalize($value),
            JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        );

        if (! is_string($json)) {
            throw new LogicException('Failed to canonicalize workflow history export.');
        }

        return $json;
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

    private static function signingKey(): ?string
    {
        $key = config('workflows.v2.history_export.signing_key');

        if (! is_string($key)) {
            return null;
        }

        $key = trim($key);

        return $key === '' ? null : $key;
    }

    private static function signingKeyId(): ?string
    {
        $keyId = config('workflows.v2.history_export.signing_key_id');

        if (! is_string($keyId)) {
            return null;
        }

        $keyId = trim($keyId);

        return $keyId === '' ? null : $keyId;
    }

    private static function dedupeKey(WorkflowRun $run): string
    {
        $key = implode(':', [
            $run->id,
            (string) $run->last_history_sequence,
            self::timestamp($run->last_progress_at ?? $run->updated_at) ?? 'unknown',
        ]);

        // Pruning leaves the sequence and progress time unchanged, so mark the
        // key; a post-prune export must not match the earlier full export.
        if ($run->details_pruned_at !== null) {
            $key .= ':details-pruned:' . self::timestamp($run->details_pruned_at);
        }

        return $key;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function summary(?WorkflowRunSummary $summary): ?array
    {
        if ($summary === null) {
            return null;
        }

        return [
            'status' => $summary->status,
            'status_bucket' => $summary->status_bucket,
            'closed_reason' => $summary->closed_reason,
            'archived_at' => self::timestamp($summary->archived_at),
            'archive_command_id' => $summary->archive_command_id,
            'archive_reason' => $summary->archive_reason,
            'business_key' => $summary->business_key,
            'visibility_labels' => $summary->visibility_labels ?? [],
            'search_attributes' => $summary->getTypedSearchAttributes(),
            'is_current_run' => (bool) $summary->is_current_run,
            'started_at' => self::timestamp($summary->started_at),
            'closed_at' => self::timestamp($summary->closed_at),
            'duration_ms' => $summary->duration_ms,
            'wait_kind' => $summary->wait_kind,
            'wait_reason' => $summary->wait_reason,
            'wait_started_at' => self::timestamp($summary->wait_started_at),
            'wait_deadline_at' => self::timestamp($summary->wait_deadline_at),
            'open_wait_id' => $summary->open_wait_id,
            'resume_source_kind' => $summary->resume_source_kind,
            'resume_source_id' => $summary->resume_source_id,
            'next_task_at' => self::timestamp($summary->next_task_at),
            'next_task_id' => $summary->next_task_id,
            'next_task_type' => $summary->next_task_type,
            'next_task_status' => $summary->next_task_status,
            'next_task_lease_expires_at' => self::timestamp($summary->next_task_lease_expires_at),
            'liveness_state' => $summary->liveness_state,
            'liveness_reason' => $summary->liveness_reason,
            'repair_attention' => (bool) $summary->repair_attention,
            'task_problem' => (bool) $summary->task_problem,
            'task_problem_badge' => $summary->task_problem_badge,
            'exception_count' => (int) $summary->exception_count,
            'history_event_count' => (int) $summary->history_event_count,
            'history_size_bytes' => (int) $summary->history_size_bytes,
            'history_fan_out' => (int) ($summary->history_fan_out ?? 0),
            'continue_as_new_recommended' => (bool) $summary->continue_as_new_recommended,
            'history_budget_pressure' => is_string($summary->history_budget_pressure)
                ? $summary->history_budget_pressure
                : 'ok',
            'sort_timestamp' => self::timestamp($summary->sort_timestamp),
            'sort_key' => $summary->sort_key,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function historyEvent(WorkflowHistoryEvent $event): array
    {
        return [
            'id' => $event->id,
            'sequence' => $event->sequence,
            'type' => $event->event_type->value,
            'workflow_task_id' => $event->workflow_task_id,
            'workflow_command_id' => $event->workflow_command_id,
            'recorded_at' => self::timestamp($event->recorded_at),
            'payload' => self::normalizeStoredPayloadReferences($event->payload ?? []),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function command(WorkflowCommand $command): array
    {
        return [
            'id' => $command->id,
            'sequence' => $command->command_sequence,
            'message_sequence' => $command->message_sequence,
            'type' => $command->command_type->value,
            'target_scope' => $command->target_scope,
            'requested_run_id' => $command->requestedRunId(),
            'resolved_run_id' => $command->resolvedRunId(),
            'target_name' => self::commandPayloadStoredExternally($command) ? null : $command->targetName(),
            'payload_codec' => $command->payload_codec,
            'payload' => self::payloadValue($command->payload),
            'source' => $command->source,
            'context' => $command->publicContext(),
            'caller_label' => $command->callerLabel(),
            'principal_type' => $command->principalType(),
            'principal_id' => $command->principalId(),
            'principal_label' => $command->principalLabel(),
            'auth_status' => $command->authStatus(),
            'auth_method' => $command->authMethod(),
            'request_method' => $command->requestMethod(),
            'request_path' => $command->requestPath(),
            'request_route_name' => $command->requestRouteName(),
            'request_fingerprint' => $command->requestFingerprint(),
            'request_id' => $command->requestId(),
            'correlation_id' => $command->correlationId(),
            'status' => $command->status->value,
            'outcome' => $command->outcome?->value,
            'reason' => self::commandReason($command),
            'rejection_reason' => $command->rejection_reason,
            'validation_errors' => self::commandPayloadStoredExternally($command) ? [] : $command->validationErrors(),
            'accepted_at' => self::timestamp($command->accepted_at),
            'applied_at' => self::timestamp($command->applied_at),
            'rejected_at' => self::timestamp($command->rejected_at),
        ];
    }

    private static function commandPayloadStoredExternally(WorkflowCommand $command): bool
    {
        $payload = self::stringValue($command->payload);

        return $payload !== null && ExternalPayloads::isStoredReference($payload);
    }

    private static function commandReason(WorkflowCommand $command): ?string
    {
        if ($command->status === CommandStatus::Rejected) {
            return $command->commandReason();
        }

        return self::commandPayloadStoredExternally($command) ? null : $command->commandReason();
    }

    /**
     * @return array<string, mixed>
     */
    private static function update(WorkflowUpdate $update): array
    {
        return [
            'id' => $update->id,
            'command_id' => $update->workflow_command_id,
            'command_sequence' => $update->command_sequence,
            'workflow_sequence' => $update->workflow_sequence,
            'name' => $update->update_name,
            'status' => $update->status->value,
            'outcome' => $update->outcome?->value,
            'rejection_reason' => $update->rejection_reason,
            'validation_errors' => $update->normalizedValidationErrors(),
            'failure_id' => $update->failure_id,
            'accepted_at' => self::timestamp($update->accepted_at),
            'applied_at' => self::timestamp($update->applied_at),
            'rejected_at' => self::timestamp($update->rejected_at),
            'closed_at' => self::timestamp($update->closed_at),
            'payload_codec' => $update->payload_codec,
            'arguments' => self::payloadValue($update->arguments),
            'result' => self::payloadValue($update->result),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function signal(WorkflowSignal $signal): array
    {
        return [
            'id' => $signal->id,
            'command_id' => $signal->workflow_command_id,
            'command_sequence' => $signal->command_sequence,
            'workflow_sequence' => $signal->workflow_sequence,
            'name' => $signal->signal_name,
            'signal_wait_id' => $signal->signal_wait_id,
            'target_scope' => $signal->target_scope,
            'requested_run_id' => $signal->requested_workflow_run_id,
            'resolved_run_id' => $signal->resolved_workflow_run_id,
            'status' => $signal->status->value,
            'outcome' => $signal->outcome?->value,
            'rejection_reason' => $signal->rejection_reason,
            'validation_errors' => $signal->normalizedValidationErrors(),
            'received_at' => self::timestamp($signal->received_at),
            'applied_at' => self::timestamp($signal->applied_at),
            'rejected_at' => self::timestamp($signal->rejected_at),
            'closed_at' => self::timestamp($signal->closed_at),
            'payload_codec' => $signal->payload_codec,
            'arguments' => self::payloadValue($signal->arguments),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function task(WorkflowTask $task): array
    {
        return [
            'id' => $task->id,
            'type' => $task->task_type->value,
            'status' => $task->status->value,
            'payload' => $task->payload ?? [],
            'connection' => $task->connection,
            'queue' => $task->queue,
            'compatibility' => $task->compatibility,
            'attempt_count' => $task->attempt_count,
            'repair_count' => $task->repair_count,
            'available_at' => self::timestamp($task->available_at),
            'leased_at' => self::timestamp($task->leased_at),
            'lease_owner' => $task->lease_owner,
            'lease_expires_at' => self::timestamp($task->lease_expires_at),
            'last_dispatch_attempt_at' => self::timestamp($task->last_dispatch_attempt_at),
            'last_dispatched_at' => self::timestamp($task->last_dispatched_at),
            'last_dispatch_error' => $task->last_dispatch_error,
            'last_claim_failed_at' => self::timestamp($task->last_claim_failed_at),
            'last_claim_error' => $task->last_claim_error,
            'repair_available_at' => self::timestamp($task->repair_available_at),
            'created_at' => self::timestamp($task->created_at),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function activitySnapshots(WorkflowRun $run): array
    {
        $run->loadMissing(['activityExecutions.attempts', 'historyEvents']);

        $states = self::rawActivityStatesById($run);

        return array_values(array_map(
            static function (array $activity) use ($states): array {
                $activityId = self::stringValue($activity['id'] ?? null);
                $state = $activityId !== null && is_array($states[$activityId] ?? null)
                    ? $states[$activityId]
                    : [];

                return self::activityState($activity, $state);
            },
            RunActivityView::activitiesForRun($run),
        ));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function rawActivityStatesById(WorkflowRun $run): array
    {
        $states = [];
        $executions = $run->activityExecutions->keyBy('id');

        foreach (self::activityEvents($run) as $event) {
            $snapshot = ActivitySnapshot::fromEvent($event);
            $activityId = is_array($snapshot) && is_string($snapshot['id'] ?? null)
                ? $snapshot['id']
                : null;

            if ($activityId === null) {
                continue;
            }

            $state = $states[$activityId] ?? [
                'id' => $activityId,
            ];
            $eventTypes = is_array($state['history_event_types'] ?? null)
                ? $state['history_event_types']
                : [];
            $eventTypes[] = $event->event_type->value;

            $state['history_authority'] = RunActivityView::HISTORY_AUTHORITY_TYPED;
            $state['history_event_types'] = array_values(array_unique($eventTypes));

            $states[$activityId] = ActivitySnapshot::merge($state, $snapshot);
        }

        foreach ($run->activityExecutions as $execution) {
            if (! $execution instanceof ActivityExecution || array_key_exists($execution->id, $states)) {
                continue;
            }

            $snapshot = ActivitySnapshot::fromExecution($execution);
            $snapshot['history_event_types'] = [];
            $snapshot['row_status'] = $execution->status?->value;

            if (in_array($execution->status, [ActivityStatus::Pending, ActivityStatus::Running], true)) {
                $snapshot['history_authority'] = RunActivityView::HISTORY_AUTHORITY_MUTABLE_OPEN_FALLBACK;
            } else {
                $snapshot['history_authority'] = RunActivityView::HISTORY_AUTHORITY_UNSUPPORTED_TERMINAL;
                $snapshot['history_unsupported_reason'] = RunActivityView::UNSUPPORTED_TERMINAL_REASON;
                unset($snapshot['result'], $snapshot['closed_at'], $snapshot['exception']);
            }

            $states[$execution->id] = $snapshot;
        }

        foreach ($states as $activityId => $state) {
            /** @var ActivityExecution|null $execution */
            $execution = $executions->get($activityId);
            $states[$activityId] = self::mergeActivityExecutionMetadata($state, $execution);
        }

        return $states;
    }

    /**
     * @return iterable<WorkflowHistoryEvent>
     */
    private static function activityEvents(WorkflowRun $run): iterable
    {
        return $run->historyEvents
            ->filter(static fn (WorkflowHistoryEvent $event): bool => in_array($event->event_type, [
                HistoryEventType::ActivityScheduled,
                HistoryEventType::ActivityStarted,
                HistoryEventType::ActivityHeartbeatRecorded,
                HistoryEventType::ActivityRetryScheduled,
                HistoryEventType::ActivityCompleted,
                HistoryEventType::ActivityFailed,
                HistoryEventType::ActivityCancelled,
                HistoryEventType::ActivityTimedOut,
            ], true))
            ->sortBy('sequence');
    }

    /**
     * @return array<string, mixed>
     */
    private static function activityState(array $activity, array $state = []): array
    {
        $unsupportedReason = self::stringValue($activity['history_unsupported_reason'] ?? null);
        $rawResult = self::payloadValue($state['result'] ?? null);
        $historyAuthority = self::stringValue($activity['history_authority'] ?? null)
            ?? self::stringValue($state['history_authority'] ?? null);

        return [
            'id' => $activity['id'] ?? ($state['id'] ?? null),
            'idempotency_key' => $activity['idempotency_key'] ?? ($state['idempotency_key'] ?? ($state['id'] ?? null)),
            'sequence' => $activity['sequence'] ?? ($state['sequence'] ?? null),
            'activity_type' => $activity['type'] ?? ($state['type'] ?? null),
            'activity_class' => $activity['class'] ?? ($state['class'] ?? null),
            'execution_mode' => self::stringValue($activity['execution_mode'] ?? null)
                ?? self::stringValue($state['execution_mode'] ?? null),
            'local_activity' => ($activity['local_activity'] ?? null) === true
                || ($state['local_activity'] ?? null) === true,
            'payload_codec' => $activity['payload_codec'] ?? ($state['payload_codec'] ?? null),
            'status' => $activity['status'] ?? ($state['status'] ?? 'pending'),
            'source_status' => self::stringValue($activity['row_status'] ?? null)
                ?? self::stringValue($state['row_status'] ?? null)
                ?? self::stringValue($state['status'] ?? null)
                ?? self::stringValue($activity['status'] ?? null)
                ?? 'pending',
            'history_authority' => $historyAuthority,
            'diagnostic_only' => $historyAuthority !== null
                && $historyAuthority !== RunActivityView::HISTORY_AUTHORITY_TYPED,
            'history_event_types' => is_array($activity['history_event_types'] ?? null)
                ? array_values(array_filter(
                    $activity['history_event_types'] ?? [],
                    static fn (mixed $eventType): bool => is_string($eventType) && $eventType !== '',
                ))
                : [],
            'history_unsupported_reason' => $unsupportedReason,
            'reused_from_run_id' => $activity['reused_from_run_id'] ?? ($state['reused_from_run_id'] ?? null),
            'reused_activity_execution_id' => $activity['reused_activity_execution_id'] ?? ($state['reused_activity_execution_id'] ?? null),
            'reused_recorded_at' => $activity['reused_recorded_at'] ?? ($state['reused_recorded_at'] ?? null),
            'row_status' => self::stringValue($activity['row_status'] ?? null)
                ?? self::stringValue($state['row_status'] ?? null),
            'parallel_group_kind' => $activity['parallel_group_kind'] ?? ($state['parallel_group_kind'] ?? null),
            'parallel_group_id' => $activity['parallel_group_id'] ?? ($state['parallel_group_id'] ?? null),
            'parallel_group_base_sequence' => $activity['parallel_group_base_sequence'] ?? ($state['parallel_group_base_sequence'] ?? null),
            'parallel_group_size' => $activity['parallel_group_size'] ?? ($state['parallel_group_size'] ?? null),
            'parallel_group_index' => $activity['parallel_group_index'] ?? ($state['parallel_group_index'] ?? null),
            'parallel_group_path' => $activity['parallel_group_path'] ?? ($state['parallel_group_path'] ?? []),
            'connection' => $activity['connection'] ?? ($state['connection'] ?? null),
            'queue' => $activity['queue'] ?? ($state['queue'] ?? null),
            'retry_policy' => $state['retry_policy'] ?? ($activity['retry_policy'] ?? null),
            ...(isset($state[EntityReferenceArguments::POSITIONS]) ? [
                EntityReferenceArguments::POSITIONS => $state[EntityReferenceArguments::POSITIONS],
            ] : []),
            'attempt_count' => self::intValue($activity['attempt_count'] ?? null)
                ?? self::intValue($state['attempt_count'] ?? null)
                ?? 0,
            'current_attempt_id' => $activity['attempt_id'] ?? ($state['attempt_id'] ?? null),
            'current_worker_attempt_id' => $activity['worker_attempt_id'] ?? null,
            'arguments' => self::payloadValue($state['arguments'] ?? null),
            'result' => $unsupportedReason === RunActivityView::UNSUPPORTED_TERMINAL_REASON
                ? null
                : $rawResult,
            'created_at' => self::timestamp($activity['created_at'] ?? ($state['created_at'] ?? null)),
            'started_at' => self::timestamp($activity['started_at'] ?? ($state['started_at'] ?? null)),
            'last_heartbeat_at' => self::timestamp(
                $activity['last_heartbeat_at'] ?? ($state['last_heartbeat_at'] ?? null)
            ),
            'last_heartbeat_progress' => HeartbeatProgress::fromStored(
                $activity['last_heartbeat_progress'] ?? ($state['last_heartbeat_progress'] ?? null),
            ),
            'closed_at' => $unsupportedReason === RunActivityView::UNSUPPORTED_TERMINAL_REASON
                ? null
                : self::timestamp($activity['closed_at'] ?? ($state['closed_at'] ?? null)),
            'attempts' => self::activityAttempts($activity),
        ];
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function mergeActivityExecutionMetadata(array $state, ?ActivityExecution $execution): array
    {
        if (! $execution instanceof ActivityExecution) {
            return $state;
        }

        if (($state['history_authority'] ?? null) !== RunActivityView::HISTORY_AUTHORITY_TYPED) {
            return $state;
        }

        $snapshot = ActivitySnapshot::fromExecution($execution);

        foreach ([
            'sequence',
            'type',
            'class',
            'execution_mode',
            'local_activity',
            'payload_codec',
            'retry_policy',
            'connection',
            'queue',
            'arguments',
        ] as $key) {
            if (! array_key_exists($key, $state) && array_key_exists($key, $snapshot)) {
                $state[$key] = $snapshot[$key];
            }
        }

        return $state;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function activityAttempts(array $activity): array
    {
        $activityId = self::stringValue($activity['id'] ?? null);
        $attempts = [];

        foreach ($activity['attempts'] ?? [] as $attempt) {
            if (! is_array($attempt)) {
                continue;
            }

            $attempts[] = [
                'id' => $attempt['id'] ?? null,
                'worker_attempt_id' => $attempt['worker_attempt_id'] ?? null,
                'activity_execution_id' => $activityId,
                'workflow_task_id' => $attempt['task_id'] ?? null,
                'attempt_number' => $attempt['attempt_number'] ?? null,
                'status' => $attempt['status'] ?? null,
                'lease_owner' => $attempt['lease_owner'] ?? null,
                'started_at' => self::timestamp($attempt['started_at'] ?? null),
                'last_heartbeat_at' => self::timestamp($attempt['last_heartbeat_at'] ?? null),
                'last_heartbeat_progress' => HeartbeatProgress::fromStored($attempt['last_heartbeat_progress'] ?? null),
                'lease_expires_at' => self::timestamp($attempt['lease_expires_at'] ?? null),
                'closed_at' => self::timestamp($attempt['closed_at'] ?? null),
            ];
        }

        return $attempts;
    }

    /**
     * @return array<string, mixed>
     */
    private static function activity(array $activity): array
    {
        return [
            'id' => $activity['id'] ?? null,
            'idempotency_key' => $activity['idempotency_key'] ?? null,
            'sequence' => $activity['sequence'] ?? null,
            'activity_type' => $activity['activity_type'] ?? null,
            'activity_class' => $activity['activity_class'] ?? null,
            'execution_mode' => $activity['execution_mode'] ?? null,
            'local_activity' => (bool) ($activity['local_activity'] ?? false),
            'payload_codec' => $activity['payload_codec'] ?? null,
            'status' => $activity['status'] ?? null,
            'source_status' => $activity['source_status'] ?? ($activity['status'] ?? null),
            'history_authority' => $activity['history_authority'] ?? null,
            'diagnostic_only' => (bool) ($activity['diagnostic_only'] ?? false),
            'history_event_types' => is_array($activity['history_event_types'] ?? null)
                ? array_values($activity['history_event_types'])
                : [],
            'history_unsupported_reason' => $activity['history_unsupported_reason'] ?? null,
            'reused_from_run_id' => $activity['reused_from_run_id'] ?? null,
            'reused_activity_execution_id' => $activity['reused_activity_execution_id'] ?? null,
            'reused_recorded_at' => $activity['reused_recorded_at'] ?? null,
            'row_status' => $activity['row_status'] ?? null,
            'parallel_group_kind' => $activity['parallel_group_kind'] ?? null,
            'parallel_group_id' => $activity['parallel_group_id'] ?? null,
            'parallel_group_base_sequence' => $activity['parallel_group_base_sequence'] ?? null,
            'parallel_group_size' => $activity['parallel_group_size'] ?? null,
            'parallel_group_index' => $activity['parallel_group_index'] ?? null,
            'parallel_group_path' => is_array($activity['parallel_group_path'] ?? null)
                ? array_values($activity['parallel_group_path'])
                : [],
            'connection' => $activity['connection'] ?? null,
            'queue' => $activity['queue'] ?? null,
            'retry_policy' => $activity['retry_policy'] ?? null,
            ...(isset($activity[EntityReferenceArguments::POSITIONS]) ? [
                EntityReferenceArguments::POSITIONS => $activity[EntityReferenceArguments::POSITIONS],
            ] : []),
            'attempt_count' => $activity['attempt_count'] ?? 0,
            'current_attempt_id' => $activity['current_attempt_id'] ?? null,
            'current_worker_attempt_id' => $activity['current_worker_attempt_id'] ?? null,
            'arguments' => $activity['arguments'] ?? null,
            'result' => $activity['result'] ?? null,
            'created_at' => self::timestamp($activity['created_at'] ?? null),
            'started_at' => self::timestamp($activity['started_at'] ?? null),
            'last_heartbeat_at' => self::timestamp($activity['last_heartbeat_at'] ?? null),
            'last_heartbeat_progress' => HeartbeatProgress::fromStored($activity['last_heartbeat_progress'] ?? null),
            'closed_at' => self::timestamp($activity['closed_at'] ?? null),
            'attempts' => is_array($activity['attempts'] ?? null) ? $activity['attempts'] : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function timer(array $timer): array
    {
        return [
            'id' => $timer['id'] ?? null,
            'sequence' => $timer['sequence'] ?? null,
            'status' => $timer['status'] ?? null,
            'source_status' => $timer['source_status'] ?? ($timer['status'] ?? null),
            'delay_seconds' => $timer['delay_seconds'] ?? null,
            'fire_at' => self::timestamp($timer['fire_at'] ?? null),
            'fired_at' => self::timestamp($timer['fired_at'] ?? null),
            'cancelled_at' => self::timestamp($timer['cancelled_at'] ?? null),
            'created_at' => self::timestamp($timer['created_at'] ?? null),
            'timer_kind' => $timer['timer_kind'] ?? null,
            'condition_wait_id' => $timer['condition_wait_id'] ?? null,
            'condition_key' => $timer['condition_key'] ?? null,
            'condition_definition_fingerprint' => $timer['condition_definition_fingerprint'] ?? null,
            'signal_wait_id' => $timer['signal_wait_id'] ?? null,
            'signal_name' => $timer['signal_name'] ?? null,
            'history_authority' => $timer['history_authority'] ?? null,
            'diagnostic_only' => (bool) ($timer['diagnostic_only'] ?? false),
            'history_event_types' => is_array($timer['history_event_types'] ?? null)
                ? array_values($timer['history_event_types'])
                : [],
            'history_unsupported_reason' => $timer['history_unsupported_reason'] ?? null,
            'row_status' => $timer['row_status'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function failure(array $failure): array
    {
        return [
            'id' => $failure['id'] ?? null,
            'source_kind' => $failure['source_kind'] ?? null,
            'source_id' => $failure['source_id'] ?? null,
            'propagation_kind' => $failure['propagation_kind'] ?? null,
            'failure_category' => $failure['failure_category'] ?? null,
            'non_retryable' => (bool) ($failure['non_retryable'] ?? false),
            'handled' => (bool) ($failure['handled'] ?? false),
            'history_authority' => $failure['history_authority'] ?? null,
            'diagnostic_only' => (bool) ($failure['diagnostic_only'] ?? false),
            'exception_type' => $failure['exception_type'] ?? null,
            'exception_class' => $failure['exception_class'] ?? null,
            'exception_resolved_class' => $failure['exception_resolved_class'] ?? null,
            'exception_resolution_source' => $failure['exception_resolution_source'] ?? null,
            'exception_resolution_error' => $failure['exception_resolution_error'] ?? null,
            'exception_replay_blocked' => $failure['exception_replay_blocked'] ?? false,
            'message' => $failure['message'] ?? null,
            'file' => $failure['file'] ?? null,
            'line' => $failure['line'] ?? null,
            'trace_preview' => $failure['trace_preview'] ?? null,
            'created_at' => self::timestamp($failure['created_at'] ?? null),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function parentLinks(WorkflowRun $run, array $entries): array
    {
        return collect($entries)
            ->map(static fn (array $entry): array => [
                'id' => $entry['id'] ?? null,
                'type' => $entry['link_type'] ?? null,
                'parent_workflow_instance_id' => $entry['parent_workflow_id']
                    ?? $entry['workflow_instance_id']
                    ?? null,
                'parent_workflow_run_id' => $entry['parent_workflow_run_id']
                    ?? $entry['workflow_run_id']
                    ?? null,
                'child_workflow_instance_id' => $run->workflow_instance_id,
                'child_workflow_run_id' => $run->id,
                'child_call_id' => $entry['child_call_id'] ?? null,
                'sequence' => $entry['sequence'] ?? null,
                'is_primary_parent' => (bool) ($entry['is_primary_parent'] ?? false),
                'run_number' => $entry['run_number'] ?? null,
                'workflow_type' => $entry['workflow_type'] ?? null,
                'class' => $entry['class'] ?? null,
                'status' => $entry['status'] ?? null,
                'status_bucket' => $entry['status_bucket'] ?? null,
                'closed_reason' => $entry['closed_reason'] ?? null,
                'created_at' => self::timestamp($entry['created_at'] ?? null),
                'history_authority' => $entry['history_authority'] ?? null,
                'diagnostic_only' => (bool) ($entry['diagnostic_only'] ?? false),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function childLinks(WorkflowRun $run, array $entries): array
    {
        return collect($entries)
            ->map(static fn (array $entry): array => [
                'id' => $entry['id'] ?? null,
                'type' => $entry['link_type'] ?? null,
                'parent_workflow_instance_id' => $run->workflow_instance_id,
                'parent_workflow_run_id' => $run->id,
                'child_workflow_instance_id' => $entry['child_workflow_id']
                    ?? $entry['workflow_instance_id']
                    ?? null,
                'child_workflow_run_id' => $entry['child_workflow_run_id']
                    ?? $entry['workflow_run_id']
                    ?? null,
                'child_call_id' => $entry['child_call_id'] ?? null,
                'sequence' => $entry['sequence'] ?? null,
                'is_primary_parent' => (bool) ($entry['is_primary_parent'] ?? false),
                'run_number' => $entry['run_number'] ?? null,
                'workflow_type' => $entry['workflow_type'] ?? null,
                'class' => $entry['class'] ?? null,
                'status' => $entry['status'] ?? null,
                'status_bucket' => $entry['status_bucket'] ?? null,
                'closed_reason' => $entry['closed_reason'] ?? null,
                'created_at' => self::timestamp($entry['created_at'] ?? null),
                'history_authority' => $entry['history_authority'] ?? null,
                'diagnostic_only' => (bool) ($entry['diagnostic_only'] ?? false),
            ])
            ->values()
            ->all();
    }

    private static function timestamp(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toJSON();
        }

        return is_string($value) && $value !== ''
            ? $value
            : null;
    }

    private static function stringValue(mixed $value): ?string
    {
        return is_string($value) && $value !== ''
            ? $value
            : null;
    }

    private static function intValue(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && is_numeric($value)
            ? (int) $value
            : null;
    }
}
