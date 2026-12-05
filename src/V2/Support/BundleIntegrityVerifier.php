<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use JsonException;
use LogicException;
use Throwable;
use Workflow\Serializers\Avro;
use Workflow\Serializers\AvroValueJsonProjection;

/**
 * Offline integrity verifier for HistoryExport bundles.
 *
 * Re-derives the canonical checksum from the bundle body (excluding the
 * recorded `integrity` block) and compares it against the recorded
 * checksum and, when configured, the HMAC signature. Also surfaces
 * structural problems an offline operator or CI runner can act on without
 * needing the workflow runtime: schema/version drift, missing required
 * sections, payload-manifest entries pointing at unavailable bytes, Avro
 * frames whose writer-schema fingerprint disagrees with the embedded
 * schema, and history events that drift from their own command rows.
 *
 * Verification has no side effects and never touches the database; it is
 * the contract surface the offline replay CLI and CI gates depend on.
 *
 * @api Stable v2 contract surface for offline replay verification.
 */
final class BundleIntegrityVerifier
{
    public const REPORT_SCHEMA = 'durable-workflow.v2.history-bundle-verification';

    public const REPORT_SCHEMA_VERSION = 1;

    public const STATUS_OK = 'ok';

    public const STATUS_WARNING = 'warning';

    public const STATUS_FAILED = 'failed';

    public const SEVERITY_INFO = 'info';

    public const SEVERITY_WARNING = 'warning';

    public const SEVERITY_ERROR = 'error';

    /**
     * Verify a decoded history-export bundle.
     *
     * @param array<string, mixed> $bundle
     * @param string|null $signingKey HMAC key used to verify the signature; when null falls back to config().
     *
     * @return array{
     *     schema: string,
     *     schema_version: int,
     *     status: string,
     *     bundle: array{
     *         schema: ?string,
     *         schema_version: ?int,
     *         exported_at: ?string,
     *         dedupe_key: ?string,
     *         workflow_run_id: ?string,
     *         workflow_instance_id: ?string,
     *         history_event_count: int,
     *     },
     *     integrity: array{
     *         present: bool,
     *         canonicalization: ?string,
     *         checksum_algorithm: ?string,
     *         expected_checksum: ?string,
     *         recomputed_checksum: ?string,
     *         checksum_matches: ?bool,
     *         signature_algorithm: ?string,
     *         signature_present: bool,
     *         signature_verified: ?bool,
     *         key_id: ?string,
     *     },
     *     summary: array{
     *         errors: int,
     *         warnings: int,
     *         info: int,
     *         findings_by_rule: array<string, int>
     *     },
     *     findings: list<array{
     *         rule: string,
     *         severity: string,
     *         message: string,
     *         path: ?string,
     *         context: array<string, mixed>
     *     }>
     * }
     */
    public static function verify(array $bundle, ?string $signingKey = null): array
    {
        $findings = [];
        $rawIntegrity = $bundle['integrity'] ?? null;
        $unsignedBundle = $bundle;
        unset($unsignedBundle['integrity']);
        if (($bundle['schema_version'] ?? null) === HistoryExport::TRACKED_SCHEMA_VERSION
            && ($unsignedBundle['workflow_task_open_turn']['staged_patch_states'] ?? null) instanceof \stdClass) {
            $unsignedBundle['workflow_task_open_turn']['staged_patch_states'] =
                (array) $unsignedBundle['workflow_task_open_turn']['staged_patch_states'];
        }

        self::checkSchema($bundle, $findings);
        self::checkRequiredSections($bundle, $findings);
        self::checkRunReferences($bundle, $findings);
        self::checkRetainedDetails($bundle, $findings);
        self::checkPayloadManifest($bundle, $findings);
        self::checkHistoryEvents($bundle, $findings);
        if (($bundle['schema_version'] ?? null) === HistoryExport::TRACKED_SCHEMA_VERSION) {
            self::checkTurnProjection($bundle, $findings);
        }
        self::checkCommandHistoryConsistency($bundle, $findings);
        self::checkRedaction($bundle, $findings);

        $integrityReport = self::checkIntegrity($rawIntegrity, $unsignedBundle, $signingKey, $findings);

        $bundleSummary = [
            'schema' => self::stringValue($bundle['schema'] ?? null),
            'schema_version' => self::intValue($bundle['schema_version'] ?? null),
            'exported_at' => self::stringValue($bundle['exported_at'] ?? null),
            'dedupe_key' => self::stringValue($bundle['dedupe_key'] ?? null),
            'workflow_run_id' => self::stringValue(($bundle['workflow']['run_id'] ?? null)),
            'workflow_instance_id' => self::stringValue(($bundle['workflow']['instance_id'] ?? null)),
            'history_event_count' => self::eventCount($bundle),
        ];

        $status = self::aggregateStatus($findings);
        $summary = self::summarizeFindings($findings);

        return [
            'schema' => self::REPORT_SCHEMA,
            'schema_version' => self::REPORT_SCHEMA_VERSION,
            'status' => $status,
            'bundle' => $bundleSummary,
            'integrity' => $integrityReport,
            'summary' => $summary,
            'findings' => $findings,
        ];
    }

    /**
     * Decode and verify a bundle from raw JSON. Surface decode failures as
     * a single `bundle_unparseable` error so callers can still emit a
     * machine-readable report instead of crashing.
     *
     * @return array<string, mixed>
     */
    public static function verifyJson(string $json, ?string $signingKey = null): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return self::unparseableReport($exception->getMessage());
        }

        if (! is_array($decoded)) {
            return self::unparseableReport('Bundle JSON must decode to an object.');
        }

        return self::verify($decoded, $signingKey);
    }

    /**
     * @param list<array{rule: string, severity: string, message: string, path: ?string, context: array<string, mixed>}> $findings
     */
    private static function checkSchema(array $bundle, array &$findings): void
    {
        $schema = self::stringValue($bundle['schema'] ?? null);
        $rawVersion = $bundle['schema_version'] ?? null;
        $version = self::intValue($rawVersion);

        if ($schema === null) {
            self::addFinding(
                $findings,
                'bundle.schema_missing',
                self::SEVERITY_ERROR,
                'Bundle is missing the schema field.',
                'schema'
            );
        } elseif ($schema !== HistoryExport::SCHEMA) {
            self::addFinding(
                $findings,
                'bundle.schema_unexpected',
                self::SEVERITY_ERROR,
                sprintf('Bundle schema [%s] does not match expected [%s].', $schema, HistoryExport::SCHEMA),
                'schema',
                [
                    'expected' => HistoryExport::SCHEMA,
                    'actual' => $schema,
                ],
            );
        }

        if ($version === null) {
            self::addFinding(
                $findings,
                'bundle.schema_version_missing',
                self::SEVERITY_ERROR,
                'Bundle is missing schema_version.',
                'schema_version'
            );
        } elseif ($version === HistoryExport::TRACKED_SCHEMA_VERSION && ! is_int($rawVersion)) {
            self::addFinding(
                $findings,
                'bundle.schema_version_invalid',
                self::SEVERITY_ERROR,
                'Tracked history export schema_version must be an integer.',
                'schema_version',
            );
        } elseif (! in_array($version, [HistoryExport::SCHEMA_VERSION, HistoryExport::TRACKED_SCHEMA_VERSION], true)) {
            self::addFinding(
                $findings,
                'bundle.schema_version_unsupported',
                self::SEVERITY_ERROR,
                sprintf(
                    'Bundle schema_version %d is unsupported. This verifier accepts history export formats %d and %d.',
                    $version,
                    HistoryExport::SCHEMA_VERSION,
                    HistoryExport::TRACKED_SCHEMA_VERSION,
                ),
                'schema_version',
                [
                    'expected' => HistoryExport::SCHEMA_VERSION,
                    'actual' => $version,
                ],
            );
        }

        if (self::stringValue($bundle['exported_at'] ?? null) === null) {
            self::addFinding(
                $findings,
                'bundle.exported_at_missing',
                self::SEVERITY_WARNING,
                'Bundle is missing exported_at; replay reports cannot be ordered without it.',
                'exported_at',
            );
        }
    }

    /**
     * @param array<string, mixed> $bundle
     * @param list<array{rule: string, severity: string, message: string, path: ?string, context: array<string, mixed>}> $findings
     */
    private static function checkTurnProjection(array $bundle, array &$findings): void
    {
        $turns = $bundle['workflow_task_turns'] ?? null;
        $inputs = $bundle['workflow_task_turn_inputs'] ?? null;
        if (! is_array($turns) || ! array_is_list($turns) || ! is_array($inputs) || ! array_is_list($inputs)) {
            self::addFinding(
                $findings,
                'bundle.turn_projection_invalid',
                self::SEVERITY_ERROR,
                'A tracked history export requires ordered turn and input lists.',
                'workflow_task_turns'
            );

            return;
        }

        $head = self::intValue($bundle['workflow']['last_history_sequence'] ?? null);
        $bounds = self::turnBounds($turns, $head, $findings);
        if ($bounds === null) {
            return;
        }

        $last = array_key_last($bounds);
        $open = $bundle['workflow_task_open_turn'] ?? null;
        if ($last !== null && $bounds[$last] === null
            ? ! self::validOpenTurn($open, $last)
            : array_key_exists('workflow_task_open_turn', $bundle)) {
            self::addFinding(
                $findings,
                'bundle.open_turn_invalid',
                self::SEVERITY_ERROR,
                'The open turn record must match the final open turn.',
                'workflow_task_open_turn'
            );
        }

        self::checkTurnApplications($bundle, $inputs, $bounds, $head, $findings);
    }

    /**
     * @param list<mixed> $turns
     * @param list<array{rule: string, severity: string, message: string, path: ?string, context: array<string, mixed>}> $findings
     * @return array<int, int|null>|null
     */
    private static function turnBounds(array $turns, ?int $head, array &$findings): ?array
    {
        $previousEnd = 0;
        $bounds = [];
        foreach ($turns as $index => $turn) {
            $start = $turn['history_start_sequence'] ?? null;
            $end = $turn['history_end_sequence'] ?? null;
            if (! is_array($turn) || ! array_key_exists('history_end_sequence', $turn)
                || ($turn['turn_sequence'] ?? null) !== $index + 1 || $previousEnd === null
                || ! is_int($start) || $start < $previousEnd
                || ($end !== null && (! is_int($end) || $end < $start))
                || ($head !== null && ($end ?? $start) > $head)) {
                self::addFinding(
                    $findings,
                    'bundle.turn_projection_invalid',
                    self::SEVERITY_ERROR,
                    'The turn does not follow the recorded history order.',
                    'workflow_task_turns.' . $index
                );

                return null;
            }
            $bounds[$index + 1] = $end;
            $previousEnd = $end;
        }

        return $bounds;
    }

    private static function validOpenTurn(mixed $open, int $sequence): bool
    {
        $states = $open['staged_patch_states'] ?? null;
        if (! is_array($open) || ($open['turn_sequence'] ?? null) !== $sequence
            || self::stringValue($open['workflow_task_id'] ?? null) === null
            || (! is_array($states) && ! $states instanceof \stdClass)) {
            return false;
        }
        foreach ((array) $states as $changeId => $state) {
            $id = (string) $changeId;
            if ($id === '' || trim($id) !== $id || ! in_array($state, ['unready', 'inactive', 'active'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $bundle
     * @param list<mixed> $inputs
     * @param array<int, int|null> $bounds
     * @param list<array{rule: string, severity: string, message: string, path: ?string, context: array<string, mixed>}> $findings
     */
    private static function checkTurnApplications(
        array $bundle,
        array $inputs,
        array $bounds,
        ?int $head,
        array &$findings
    ): void {
        $complete = ($bundle['history_complete'] ?? false) === true;
        $events = is_array($bundle['history_events'] ?? null) ? $bundle['history_events'] : [];
        $sequences = [];
        if ($complete) {
            foreach ($events as $event) {
                $sequence = $event['sequence'] ?? null;
                if (is_int($sequence)) {
                    $sequences[$sequence] = true;
                }
            }
        }
        $previousInput = 0;
        foreach ($inputs as $index => $input) {
            $history = $input['history_sequence'] ?? null;
            $turn = $input['turn_sequence'] ?? null;
            if (! is_int($history) || $history <= $previousInput || ! is_int($turn) || ! array_key_exists(
                $turn,
                $bounds
            )
                || ($head !== null && $history > $head) || ($bounds[$turn] !== null && $history > $bounds[$turn])
                || ($complete && ! isset($sequences[$history]))) {
                self::addFinding(
                    $findings,
                    'bundle.turn_application_invalid',
                    self::SEVERITY_ERROR,
                    'The input must reference its applying turn and an earlier or current history event.',
                    'workflow_task_turn_inputs.' . $index
                );

                return;
            }
            $previousInput = $history;
        }
    }

    /**
     * @param list<array{rule: string, severity: string, message: string, path: ?string, context: array<string, mixed>}> $findings
     */
    private static function checkRequiredSections(array $bundle, array &$findings): void
    {
        $required = [
            'workflow' => 'object',
            'payloads' => 'object',
            'history_events' => 'list',
            'commands' => 'list',
            'signals' => 'list',
            'updates' => 'list',
            'tasks' => 'list',
            'activities' => 'list',
            'timers' => 'list',
            'failures' => 'list',
            'links' => 'object',
            'redaction' => 'object',
            'codec_schemas' => 'object',
            'payload_manifest' => 'object',
        ];

        foreach ($required as $key => $shape) {
            if (! array_key_exists($key, $bundle)) {
                self::addFinding(
                    $findings,
                    'bundle.section_missing',
                    self::SEVERITY_ERROR,
                    sprintf('Bundle is missing required section [%s].', $key),
                    $key,
                );

                continue;
            }

            if ($shape === 'object' && ! is_array($bundle[$key])) {
                self::addFinding(
                    $findings,
                    'bundle.section_invalid',
                    self::SEVERITY_ERROR,
                    sprintf('Bundle section [%s] must be an object.', $key),
                    $key,
                );
            }

            if ($shape === 'list' && ! is_array($bundle[$key])) {
                self::addFinding(
                    $findings,
                    'bundle.section_invalid',
                    self::SEVERITY_ERROR,
                    sprintf('Bundle section [%s] must be a list.', $key),
                    $key,
                );
            }
        }
    }

    /**
     * A run whose details were pruned by retention cleanup has no history to
     * replay or import, whatever its other fields say.
     *
     * @param list<array{rule: string, severity: string, message: string, path: ?string, context: array<string, mixed>}> $findings
     */
    private static function checkRetainedDetails(array $bundle, array &$findings): void
    {
        $workflow = is_array($bundle['workflow'] ?? null) ? $bundle['workflow'] : [];

        if (($workflow['details_state'] ?? null) !== 'pruned') {
            return;
        }

        $prunedAt = self::stringValue($workflow['details_pruned_at'] ?? null);

        self::addFinding(
            $findings,
            'history.details_pruned',
            self::SEVERITY_ERROR,
            sprintf(
                'Retention cleanup pruned this run\'s details%s; the bundle has no history to replay or import.',
                $prunedAt === null ? '' : ' at ' . $prunedAt,
            ),
            'workflow.details_state',
            [
                'details_pruned_at' => $prunedAt,
                'history_complete' => $bundle['history_complete'] ?? null,
            ],
        );
    }

    /**
     * @param list<array{rule: string, severity: string, message: string, path: ?string, context: array<string, mixed>}> $findings
     */
    private static function checkRunReferences(array $bundle, array &$findings): void
    {
        $workflow = is_array($bundle['workflow'] ?? null) ? $bundle['workflow'] : [];

        $runId = self::stringValue($workflow['run_id'] ?? null);
        $instanceId = self::stringValue($workflow['instance_id'] ?? null);

        if ($runId === null) {
            self::addFinding(
                $findings,
                'workflow.run_id_missing',
                self::SEVERITY_ERROR,
                'Bundle workflow.run_id is required.',
                'workflow.run_id',
            );
        }

        if ($instanceId === null) {
            self::addFinding(
                $findings,
                'workflow.instance_id_missing',
                self::SEVERITY_ERROR,
                'Bundle workflow.instance_id is required.',
                'workflow.instance_id',
            );
        }

        if (self::stringValue($workflow['workflow_type'] ?? null) === null) {
            self::addFinding(
                $findings,
                'workflow.workflow_type_missing',
                self::SEVERITY_ERROR,
                'Bundle workflow.workflow_type is required.',
                'workflow.workflow_type',
            );
        }

        $redactionPaths = is_array($bundle['redaction']['paths'] ?? null)
            ? $bundle['redaction']['paths']
            : [];
        $memoPayloadRedacted = in_array('workflow.memo_payload', $redactionPaths, true);
        $memoProjectionRedacted = in_array('workflow.memo', $redactionPaths, true);
        $memoPayload = $workflow['memo_payload'] ?? null;

        if (! $memoPayloadRedacted && ! is_array($memoPayload)) {
            self::addFinding(
                $findings,
                'workflow.memo_payload_missing',
                self::SEVERITY_ERROR,
                'Bundle workflow.memo_payload must contain the lossless portable Avro memo authority.',
                'workflow.memo_payload',
            );
        } elseif (! $memoPayloadRedacted) {
            try {
                $memoEntries = MemoPayload::decodeEntries($memoPayload);
            } catch (Throwable $throwable) {
                self::addFinding(
                    $findings,
                    'workflow.memo_payload_invalid',
                    self::SEVERITY_ERROR,
                    'Bundle workflow.memo_payload is not a valid portable Avro memo map: '
                        . $throwable->getMessage(),
                    'workflow.memo_payload',
                );
                $memoEntries = null;
            }

            if ($memoEntries !== null && ! $memoProjectionRedacted) {
                $projection = AvroValueJsonProjection::project($memoEntries);

                if (($workflow['memo'] ?? null) !== $projection) {
                    self::addFinding(
                        $findings,
                        'workflow.memo_projection_mismatch',
                        self::SEVERITY_ERROR,
                        'Bundle workflow.memo does not match the JSON-safe projection of workflow.memo_payload.',
                        'workflow.memo',
                    );
                }
            }
        }

        $lastSequence = self::intValue($workflow['last_history_sequence'] ?? null);
        $highestSequence = self::highestHistorySequence($bundle);

        if ($lastSequence !== null && $highestSequence !== null && $lastSequence < $highestSequence) {
            self::addFinding(
                $findings,
                'workflow.last_history_sequence_stale',
                self::SEVERITY_WARNING,
                sprintf(
                    'Workflow last_history_sequence (%d) is below the highest recorded event sequence (%d); the bundle may be truncated.',
                    $lastSequence,
                    $highestSequence,
                ),
                'workflow.last_history_sequence',
                [
                    'last_history_sequence' => $lastSequence,
                    'highest_history_sequence' => $highestSequence,
                ],
            );
        }
    }

    /**
     * @param list<array{rule: string, severity: string, message: string, path: ?string, context: array<string, mixed>}> $findings
     */
    private static function checkPayloadManifest(array $bundle, array &$findings): void
    {
        $manifest = is_array($bundle['payload_manifest'] ?? null) ? $bundle['payload_manifest'] : null;

        if ($manifest === null) {
            return;
        }

        $entries = is_array($manifest['entries'] ?? null) ? $manifest['entries'] : [];

        foreach ($entries as $index => $entry) {
            if (! is_array($entry)) {
                self::addFinding(
                    $findings,
                    'payload_manifest.entry_invalid',
                    self::SEVERITY_ERROR,
                    'Payload manifest entry must be an object.',
                    "payload_manifest.entries[{$index}]",
                );

                continue;
            }

            $path = self::stringValue($entry['path'] ?? null) ?? "payload_manifest.entries[{$index}]";
            $codec = self::stringValue($entry['codec'] ?? null);
            $available = (bool) ($entry['available'] ?? false);
            $redacted = (bool) ($entry['redacted'] ?? false);
            $diagnostic = self::stringValue($entry['diagnostic'] ?? null);
            $writerSchema = self::stringValue($entry['writer_schema'] ?? null);
            $writerSchemaFingerprint = self::stringValue($entry['writer_schema_fingerprint'] ?? null);

            if ($codec === null) {
                self::addFinding(
                    $findings,
                    'payload_manifest.codec_missing',
                    self::SEVERITY_ERROR,
                    sprintf('Payload manifest entry [%s] is missing codec.', $path),
                    $path,
                );
            }

            if (! $redacted && $available && $diagnostic === 'payload_missing') {
                self::addFinding(
                    $findings,
                    'payload_manifest.payload_missing',
                    self::SEVERITY_ERROR,
                    sprintf('Manifest reports payload [%s] available but bundle has no payload bytes.', $path),
                    $path,
                );
            }

            if ($codec === 'avro' && $available && ! $redacted && $diagnostic !== 'external_storage_reference') {
                $framing = self::stringValue($entry['avro_framing'] ?? null);

                if ($framing === null) {
                    self::addFinding(
                        $findings,
                        'payload_manifest.avro_framing_missing',
                        self::SEVERITY_WARNING,
                        sprintf(
                            'Avro payload [%s] is missing framing metadata; offline decoders cannot pick a wrapper schema.',
                            $path
                        ),
                        $path,
                    );
                }

                if ($writerSchema !== null && $writerSchemaFingerprint !== null) {
                    $expected = $writerSchema === Avro::valueSchemaJson()
                        ? 'crc64-avro:' . Avro::valueSchemaFingerprint()
                        : null;

                    if ($expected === null || $expected !== $writerSchemaFingerprint) {
                        self::addFinding(
                            $findings,
                            'payload_manifest.writer_schema_fingerprint_mismatch',
                            self::SEVERITY_ERROR,
                            sprintf(
                                'Avro payload [%s] writer_schema_fingerprint disagrees with the embedded schema; offline decoders will reject this entry.',
                                $path,
                            ),
                            $path,
                            [
                                'expected' => $expected,
                                'actual' => $writerSchemaFingerprint,
                            ],
                        );
                    }
                }
            }
        }

        if (! is_array($bundle['codec_schemas'] ?? null)) {
            return;
        }

        $codecSchemas = $bundle['codec_schemas'];

        if (isset($codecSchemas['avro']) && is_array($codecSchemas['avro'])) {
            $avro = $codecSchemas['avro'];
            $current = self::stringValue($avro['current_fingerprint'] ?? null);
            $schemas = is_array($avro['writer_schemas'] ?? null) ? $avro['writer_schemas'] : [];
            $entry = $current !== null && is_array($schemas[$current] ?? null)
                ? $schemas[$current]
                : null;

            if ($current !== Avro::valueSchemaFingerprint() || $entry === null) {
                self::addFinding(
                    $findings,
                    'codec_schemas.value_schema_missing',
                    self::SEVERITY_ERROR,
                    'Avro codec metadata does not bundle the current Value writer schema.',
                    'codec_schemas.avro.writer_schemas',
                );
            } elseif (
                ($entry['schema'] ?? null) !== Avro::valueSchemaJson()
                || ($entry['fingerprint'] ?? null) !== 'crc64-avro:' . Avro::valueSchemaFingerprint()
            ) {
                self::addFinding(
                    $findings,
                    'codec_schemas.value_schema_drift',
                    self::SEVERITY_ERROR,
                    'Bundled Avro Value schema or fingerprint differs from this runtime.',
                    'codec_schemas.avro.writer_schemas.' . $current,
                );
            }
        }
    }

    /**
     * @param list<array{rule: string, severity: string, message: string, path: ?string, context: array<string, mixed>}> $findings
     */
    private static function checkHistoryEvents(array $bundle, array &$findings): void
    {
        $events = is_array($bundle['history_events'] ?? null) ? $bundle['history_events'] : [];

        if ($events === []) {
            return;
        }

        $previousSequence = null;
        $seenIds = [];

        foreach ($events as $index => $event) {
            $path = "history_events[{$index}]";

            if (! is_array($event)) {
                self::addFinding(
                    $findings,
                    'history_events.entry_invalid',
                    self::SEVERITY_ERROR,
                    'History event entry must be an object.',
                    $path,
                );

                continue;
            }

            $sequence = self::intValue($event['sequence'] ?? null);
            $type = self::stringValue($event['type'] ?? null);
            $id = self::stringValue($event['id'] ?? null);

            if ($sequence === null) {
                self::addFinding(
                    $findings,
                    'history_events.sequence_missing',
                    self::SEVERITY_ERROR,
                    'History event is missing sequence.',
                    $path,
                );
            } elseif ($previousSequence !== null && $sequence <= $previousSequence) {
                self::addFinding(
                    $findings,
                    'history_events.sequence_not_monotonic',
                    self::SEVERITY_ERROR,
                    sprintf(
                        'History event sequence %d does not advance past previous sequence %d.',
                        $sequence,
                        $previousSequence,
                    ),
                    $path,
                    [
                        'sequence' => $sequence,
                        'previous_sequence' => $previousSequence,
                    ],
                );
            }

            if ($sequence !== null) {
                $previousSequence = $sequence;
            }

            if ($type === null) {
                self::addFinding(
                    $findings,
                    'history_events.type_missing',
                    self::SEVERITY_ERROR,
                    'History event is missing type.',
                    $path,
                );
            }

            if ($id !== null) {
                if (isset($seenIds[$id])) {
                    self::addFinding(
                        $findings,
                        'history_events.id_duplicate',
                        self::SEVERITY_ERROR,
                        sprintf('History event id [%s] appears more than once.', $id),
                        $path,
                        [
                            'id' => $id,
                            'first_seen_at' => $seenIds[$id],
                        ],
                    );
                } else {
                    $seenIds[$id] = $path;
                }
            }
        }
    }

    /**
     * @param list<array{rule: string, severity: string, message: string, path: ?string, context: array<string, mixed>}> $findings
     */
    private static function checkCommandHistoryConsistency(array $bundle, array &$findings): void
    {
        $commands = is_array($bundle['commands'] ?? null) ? $bundle['commands'] : [];
        $events = is_array($bundle['history_events'] ?? null) ? $bundle['history_events'] : [];

        $eventsByCommand = [];

        foreach ($events as $event) {
            if (! is_array($event)) {
                continue;
            }

            $commandId = self::stringValue($event['workflow_command_id'] ?? null);

            if ($commandId === null) {
                continue;
            }

            $eventsByCommand[$commandId] = ($eventsByCommand[$commandId] ?? 0) + 1;
        }

        foreach ($commands as $index => $command) {
            if (! is_array($command)) {
                self::addFinding(
                    $findings,
                    'commands.entry_invalid',
                    self::SEVERITY_ERROR,
                    'Command row must be an object.',
                    "commands[{$index}]",
                );

                continue;
            }

            $id = self::stringValue($command['id'] ?? null);
            $status = self::stringValue($command['status'] ?? null);
            $outcome = self::stringValue($command['outcome'] ?? null);
            $appliedAt = self::stringValue($command['applied_at'] ?? null);
            $rejectedAt = self::stringValue($command['rejected_at'] ?? null);

            if ($id === null) {
                self::addFinding(
                    $findings,
                    'commands.id_missing',
                    self::SEVERITY_ERROR,
                    'Command row is missing id.',
                    "commands[{$index}]",
                );

                continue;
            }

            $hasEvent = isset($eventsByCommand[$id]);
            $isSettled = $status === 'applied' || $status === 'rejected'
                || $outcome === 'applied' || $outcome === 'rejected'
                || $appliedAt !== null || $rejectedAt !== null;

            if ($isSettled && ! $hasEvent) {
                self::addFinding(
                    $findings,
                    'commands.history_event_missing',
                    self::SEVERITY_WARNING,
                    sprintf(
                        'Command [%s] is settled (status=%s, outcome=%s) but no history event references it.',
                        $id,
                        $status ?? 'null',
                        $outcome ?? 'null',
                    ),
                    "commands[{$index}]",
                    [
                        'command_id' => $id,
                        'status' => $status,
                        'outcome' => $outcome,
                    ],
                );
            }
        }
    }

    /**
     * @param list<array{rule: string, severity: string, message: string, path: ?string, context: array<string, mixed>}> $findings
     */
    private static function checkRedaction(array $bundle, array &$findings): void
    {
        $redaction = is_array($bundle['redaction'] ?? null) ? $bundle['redaction'] : null;

        if ($redaction === null) {
            return;
        }

        $applied = (bool) ($redaction['applied'] ?? false);
        $paths = is_array($redaction['paths'] ?? null) ? $redaction['paths'] : [];

        if ($applied && $paths === []) {
            self::addFinding(
                $findings,
                'redaction.empty_paths',
                self::SEVERITY_INFO,
                'Redaction is marked applied but no paths were redacted; replay-diff diagnostics will treat all payloads as in-scope.',
                'redaction.paths',
            );
        }
    }

    /**
     * @param list<array{rule: string, severity: string, message: string, path: ?string, context: array<string, mixed>}> $findings
     *
     * @return array{
     *     present: bool,
     *     canonicalization: ?string,
     *     checksum_algorithm: ?string,
     *     expected_checksum: ?string,
     *     recomputed_checksum: ?string,
     *     checksum_matches: ?bool,
     *     signature_algorithm: ?string,
     *     signature_present: bool,
     *     signature_verified: ?bool,
     *     key_id: ?string
     * }
     */
    private static function checkIntegrity(
        mixed $rawIntegrity,
        array $unsignedBundle,
        ?string $signingKey,
        array &$findings,
    ): array {
        $report = [
            'present' => false,
            'canonicalization' => null,
            'checksum_algorithm' => null,
            'expected_checksum' => null,
            'recomputed_checksum' => null,
            'checksum_matches' => null,
            'signature_algorithm' => null,
            'signature_present' => false,
            'signature_verified' => null,
            'key_id' => null,
        ];

        if (! is_array($rawIntegrity)) {
            self::addFinding(
                $findings,
                'integrity.missing',
                self::SEVERITY_ERROR,
                'Bundle has no integrity block; offline replay verification cannot vouch for its contents.',
                'integrity',
            );

            return $report;
        }

        $report['present'] = true;
        $report['canonicalization'] = self::stringValue($rawIntegrity['canonicalization'] ?? null);
        $report['checksum_algorithm'] = self::stringValue($rawIntegrity['checksum_algorithm'] ?? null);
        $report['expected_checksum'] = self::stringValue($rawIntegrity['checksum'] ?? null);
        $report['signature_algorithm'] = self::stringValue($rawIntegrity['signature_algorithm'] ?? null);
        $report['key_id'] = self::stringValue($rawIntegrity['key_id'] ?? null);
        $signature = self::stringValue($rawIntegrity['signature'] ?? null);
        $report['signature_present'] = $signature !== null;

        if ($report['canonicalization'] !== 'json-recursive-ksort-v1') {
            self::addFinding(
                $findings,
                'integrity.canonicalization_unsupported',
                self::SEVERITY_ERROR,
                sprintf(
                    'Unsupported canonicalization [%s]; only json-recursive-ksort-v1 is recognized offline.',
                    $report['canonicalization'] ?? 'null'
                ),
                'integrity.canonicalization',
            );

            return $report;
        }

        if ($report['checksum_algorithm'] !== 'sha256') {
            self::addFinding(
                $findings,
                'integrity.checksum_algorithm_unsupported',
                self::SEVERITY_ERROR,
                sprintf(
                    'Unsupported checksum algorithm [%s]; only sha256 is recognized.',
                    $report['checksum_algorithm'] ?? 'null'
                ),
                'integrity.checksum_algorithm',
            );

            return $report;
        }

        try {
            $canonical = self::canonicalJson($unsignedBundle);
        } catch (JsonException|LogicException $exception) {
            self::addFinding(
                $findings,
                'integrity.canonicalization_failed',
                self::SEVERITY_ERROR,
                'Could not canonicalize bundle for integrity verification: ' . $exception->getMessage(),
                'integrity',
            );

            return $report;
        }

        $report['recomputed_checksum'] = hash('sha256', $canonical);

        if ($report['expected_checksum'] === null) {
            self::addFinding(
                $findings,
                'integrity.checksum_missing',
                self::SEVERITY_ERROR,
                'Integrity block is missing checksum.',
                'integrity.checksum',
            );

            $report['checksum_matches'] = false;
        } else {
            $report['checksum_matches'] = hash_equals($report['expected_checksum'], $report['recomputed_checksum']);

            if (! $report['checksum_matches']) {
                self::addFinding(
                    $findings,
                    'integrity.checksum_mismatch',
                    self::SEVERITY_ERROR,
                    'Recomputed bundle checksum does not match the recorded checksum; the bundle has been altered after export.',
                    'integrity.checksum',
                    [
                        'expected' => $report['expected_checksum'],
                        'actual' => $report['recomputed_checksum'],
                    ],
                );
            }
        }

        if ($report['signature_algorithm'] === null && ! $report['signature_present']) {
            return $report;
        }

        if ($report['signature_algorithm'] !== 'hmac-sha256') {
            self::addFinding(
                $findings,
                'integrity.signature_algorithm_unsupported',
                self::SEVERITY_ERROR,
                sprintf(
                    'Unsupported signature algorithm [%s]; only hmac-sha256 is recognized.',
                    $report['signature_algorithm'] ?? 'null',
                ),
                'integrity.signature_algorithm',
            );

            return $report;
        }

        if (! $report['signature_present']) {
            self::addFinding(
                $findings,
                'integrity.signature_missing',
                self::SEVERITY_ERROR,
                'Integrity block declares a signature_algorithm but carries no signature.',
                'integrity.signature',
            );

            return $report;
        }

        $resolvedKey = $signingKey ?? self::configuredSigningKey();

        if ($resolvedKey === null) {
            self::addFinding(
                $findings,
                'integrity.signature_key_unavailable',
                self::SEVERITY_WARNING,
                'Bundle is signed but no verification key is configured; signature was not verified.',
                'integrity.signature',
            );

            return $report;
        }

        $expected = hash_hmac('sha256', $canonical, $resolvedKey);
        $report['signature_verified'] = hash_equals($expected, $signature ?? '');

        if (! $report['signature_verified']) {
            self::addFinding(
                $findings,
                'integrity.signature_mismatch',
                self::SEVERITY_ERROR,
                'Bundle signature does not match the configured key; treat the bundle as untrusted.',
                'integrity.signature',
                [
                    'key_id' => $report['key_id'],
                ],
            );
        }

        return $report;
    }

    /**
     * @param list<array{rule: string, severity: string, message: string, path: ?string, context: array<string, mixed>}> $findings
     */
    private static function aggregateStatus(array $findings): string
    {
        $status = self::STATUS_OK;

        foreach ($findings as $finding) {
            if ($finding['severity'] === self::SEVERITY_ERROR) {
                return self::STATUS_FAILED;
            }

            if ($finding['severity'] === self::SEVERITY_WARNING) {
                $status = self::STATUS_WARNING;
            }
        }

        return $status;
    }

    /**
     * @param list<array{rule: string, severity: string, message: string, path: ?string, context: array<string, mixed>}> $findings
     *
     * @return array{errors: int, warnings: int, info: int, findings_by_rule: array<string, int>}
     */
    private static function summarizeFindings(array $findings): array
    {
        $errors = 0;
        $warnings = 0;
        $info = 0;
        $byRule = [];

        foreach ($findings as $finding) {
            $rule = $finding['rule'];
            $byRule[$rule] = ($byRule[$rule] ?? 0) + 1;

            match ($finding['severity']) {
                self::SEVERITY_ERROR => $errors++,
                self::SEVERITY_WARNING => $warnings++,
                self::SEVERITY_INFO => $info++,
                default => null,
            };
        }

        ksort($byRule);

        return [
            'errors' => $errors,
            'warnings' => $warnings,
            'info' => $info,
            'findings_by_rule' => $byRule,
        ];
    }

    /**
     * @param list<array{rule: string, severity: string, message: string, path: ?string, context: array<string, mixed>}> $findings
     * @param array<string, mixed> $context
     */
    private static function addFinding(
        array &$findings,
        string $rule,
        string $severity,
        string $message,
        ?string $path = null,
        array $context = [],
    ): void {
        $findings[] = [
            'rule' => $rule,
            'severity' => $severity,
            'message' => $message,
            'path' => $path,
            'context' => $context,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function unparseableReport(string $message): array
    {
        return [
            'schema' => self::REPORT_SCHEMA,
            'schema_version' => self::REPORT_SCHEMA_VERSION,
            'status' => self::STATUS_FAILED,
            'bundle' => [
                'schema' => null,
                'schema_version' => null,
                'exported_at' => null,
                'dedupe_key' => null,
                'workflow_run_id' => null,
                'workflow_instance_id' => null,
                'history_event_count' => 0,
            ],
            'integrity' => [
                'present' => false,
                'canonicalization' => null,
                'checksum_algorithm' => null,
                'expected_checksum' => null,
                'recomputed_checksum' => null,
                'checksum_matches' => null,
                'signature_algorithm' => null,
                'signature_present' => false,
                'signature_verified' => null,
                'key_id' => null,
            ],
            'summary' => [
                'errors' => 1,
                'warnings' => 0,
                'info' => 0,
                'findings_by_rule' => [
                    'bundle.unparseable' => 1,
                ],
            ],
            'findings' => [
                [
                    'rule' => 'bundle.unparseable',
                    'severity' => self::SEVERITY_ERROR,
                    'message' => 'Bundle JSON could not be decoded: ' . $message,
                    'path' => null,
                    'context' => [],
                ],
            ],
        ];
    }

    private static function eventCount(array $bundle): int
    {
        $events = $bundle['history_events'] ?? null;

        return is_array($events) ? count($events) : 0;
    }

    private static function highestHistorySequence(array $bundle): ?int
    {
        $events = is_array($bundle['history_events'] ?? null) ? $bundle['history_events'] : [];
        $highest = null;

        foreach ($events as $event) {
            if (! is_array($event)) {
                continue;
            }

            $sequence = self::intValue($event['sequence'] ?? null);

            if ($sequence !== null && ($highest === null || $sequence > $highest)) {
                $highest = $sequence;
            }
        }

        return $highest;
    }

    private static function canonicalJson(mixed $value): string
    {
        $json = json_encode(
            self::canonicalize($value),
            JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        );

        if (! is_string($json)) {
            throw new LogicException('Failed to canonicalize history bundle.');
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

    private static function configuredSigningKey(): ?string
    {
        if (! function_exists('config')) {
            return null;
        }

        $key = config('workflows.v2.history_export.signing_key');

        if (! is_string($key)) {
            return null;
        }

        $key = trim($key);

        return $key === '' ? null : $key;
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

        if (is_string($value) && is_numeric($value) && (string) (int) $value === $value) {
            return (int) $value;
        }

        return null;
    }
}
