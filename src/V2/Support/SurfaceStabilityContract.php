<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

/**
 * Canonical, machine-readable mirror of the platform-wide compatibility
 * and release-authority contract published at
 * https://durable-workflow.com/docs/compatibility/.
 *
 * The doc page is the human-readable authority. This class is the same
 * contract in machine-readable form so that server endpoints, CI gates,
 * and per-package stability docs can validate themselves against one
 * source of truth instead of inferring stability from scattered prose
 * or package metadata.
 *
 * The contract is published on the docs site, as that doc page and as
 * the JSON mirror at https://durable-workflow.com/compatibility-contract.json.
 * The package ships the same bytes at `resources/compatibility-contract.json`,
 * pinned by MIRROR_SHA256; tests require manifest() to equal that document,
 * and docs-site CI requires the mirror to be byte-identical to it. The
 * server does not re-export the contract from `GET /api/cluster/info`.
 *
 * The contract describes the platform, whose server is the native Server.
 * `surface_families.worker_protocol.negotiation` therefore states what the
 * native Server advertises, not WorkerProtocolVersion::VERSION: this package
 * can implement newer worker-protocol minors for its own worker bridge before
 * the native Server advertises them.
 *
 * Adding a surface family, changing its stability level, changing the
 * patch/minor/major rules, or changing the diagnostic-vs-guaranteed
 * field rule is a contract change. Bump VERSION and MIRROR_SHA256, and
 * align the packaged JSON document, the doc page and the JSON mirror in the
 * same change. Removing a surface family is a major change.
 *
 * @api Stable class surface.
 */
final class SurfaceStabilityContract
{
    public const SCHEMA = 'durable-workflow.v2.surface-stability.contract';

    public const VERSION = 9;

    public const PACKAGE_CONTRACT_PATH = 'resources/compatibility-contract.json';

    public const MIRROR_SHA256 = 'de4b4f9ab867db5e93f3d1e0a7ffba214309ee7a448415f780955993f0e24a5e';

    public const AUTHORITY_URL = 'https://durable-workflow.com/docs/compatibility/';

    /**
     * The worker protocol version the native Server advertises in
     * `worker_protocol.version` from `GET /api/cluster/info`.
     */
    public const NATIVE_SERVER_WORKER_PROTOCOL_VERSION = '1.20';

    public const STABILITY_FROZEN = 'frozen';

    public const STABILITY_STABLE = 'stable';

    public const STABILITY_PRERELEASE = 'prerelease';

    public const STABILITY_EXPERIMENTAL = 'experimental';

    public const STABILITY_LEVELS = [
        self::STABILITY_FROZEN,
        self::STABILITY_STABLE,
        self::STABILITY_PRERELEASE,
        self::STABILITY_EXPERIMENTAL,
    ];

    /**
     * @return array<string, mixed>
     */
    public static function manifest(): array
    {
        return [
            'schema' => self::SCHEMA,
            'version' => self::VERSION,
            'authority_url' => self::AUTHORITY_URL,
            'stability_levels' => self::stabilityLevels(),
            'release_rules' => self::releaseRules(),
            'field_visibility_rule' => self::fieldVisibilityRule(),
            'surface_families' => self::surfaceFamilies(),
            'release_check' => self::releaseCheck(),
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function stabilityLevelValues(): array
    {
        return self::STABILITY_LEVELS;
    }

    /**
     * @return array<string, array<string, string>>
     */
    private static function stabilityLevels(): array
    {
        return [
            self::STABILITY_FROZEN => [
                'meaning' => 'Wire-format or persisted shape that must decode the same way for the workflow lifetime. Renaming, removing, or repurposing a field is a protocol break, never a minor change. Treat any new shape as a parallel primitive with a new type name.',
                'breaking_change_release' => 'parallel_primitive_only',
            ],
            self::STABILITY_STABLE => [
                'meaning' => 'Public surface covered by the platform semver guarantee. Additive changes ship in minor releases. Removing, renaming, or narrowing the surface requires a major version.',
                'breaking_change_release' => 'major',
            ],
            self::STABILITY_PRERELEASE => [
                'meaning' => 'Public surface that is feature-complete but still allowed to change before the matching `1.0.0` / `2.0.0` cut. Breaking changes ship in clearly labelled prerelease versions and are called out in release notes.',
                'breaking_change_release' => 'prerelease_minor',
            ],
            self::STABILITY_EXPERIMENTAL => [
                'meaning' => 'Public-but-unstable surface. May change in any release, including patch releases. Callers must opt in by reading the experimental flag on the surface; release notes call out breaking changes.',
                'breaking_change_release' => 'any',
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function releaseRules(): array
    {
        return [
            'patch' => [
                'allowed_changes' => [
                    'bug fixes that preserve the documented contract',
                    'documentation fixes',
                    'dependency bumps that do not change the public surface',
                    'changes to surfaces marked `experimental`',
                ],
                'forbidden_changes' => [
                    'removing or renaming any `stable` or `frozen` field, route, command, or class',
                    'narrowing accepted input on any `stable` route or command',
                    'changing the meaning of an existing `stable` field',
                ],
            ],
            'minor' => [
                'allowed_changes' => [
                    'adding new fields, routes, commands, or classes to a `stable` surface',
                    'adding new optional parameters with safe defaults',
                    'adding new capability flags to discovery responses',
                    'promoting a `prerelease` or `experimental` surface to `stable`',
                ],
                'forbidden_changes' => [
                    'removing or renaming any `stable` or `frozen` field, route, command, or class',
                    'changing the meaning of an existing `stable` or `frozen` field',
                ],
            ],
            'major' => [
                'allowed_changes' => [
                    'removing, renaming, or narrowing a `stable` surface',
                    'increasing the required `control_plane.version` or `worker_protocol.version`',
                    'dropping a previously supported SDK or CLI version range',
                ],
                'requirements' => [
                    'announce in release notes at least one minor release before cutting the major',
                    'add the new surface alongside the old surface in a previous minor where feasible',
                    'document the migration path on the migration guide before publish',
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function fieldVisibilityRule(): array
    {
        return [
            'guaranteed_fields' => [
                'definition' => 'Fields that are part of the documented contract for a `stable` or `frozen` surface. Producers must keep emitting them in the documented shape; consumers may rely on their presence and meaning.',
                'change_rule' => 'Changing a guaranteed field follows the surface\'s stability level. Removing or renaming a guaranteed field on a `stable` surface is a major change.',
            ],
            'diagnostic_only_fields' => [
                'definition' => 'Fields that are emitted for human triage, debugging, and observability. They are not part of the documented contract and consumers must not gate behavior on them.',
                'change_rule' => 'May be added, renamed, or removed in any minor release. They must be marked `diagnostic_only: true` (or the doc-page equivalent) wherever they are documented.',
                'consumer_obligation' => 'Treat unknown diagnostic fields as additive. Do not parse, persist, or branch on diagnostic fields in production decision logic.',
            ],
            'unknown_field_policy' => 'Unknown additive fields on a `stable` or `frozen` shape must be ignored by older consumers. Unknown required fields must fail closed.',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function surfaceFamilies(): array
    {
        return [
            'server_api' => [
                'description' => 'Standalone Durable Workflow server HTTP API: control-plane routes, namespace routes, schedule routes, system routes, and the discovery endpoints `/api/health`, `/api/ready`, `/api/cluster/info`.',
                'stability_level' => self::STABILITY_STABLE,
                'authority_manifest' => 'control_plane',
                'requires_protocol_header' => 'X-Durable-Workflow-Control-Plane-Version',
                'breaking_change_release' => 'major',
                'notes' => 'Per-route version is governed by the `control_plane.request_contract` and `control_plane.response.contract` schema/version pairs published from `/api/cluster/info`. The top-level server `version` is build identity, not the client compatibility authority.',
            ],
            'worker_protocol' => [
                'description' => 'Worker-plane HTTP API used by external SDK workers to register, poll, heartbeat, manage worker-session leases, complete, and fail workflow, activity, and query tasks.',
                'stability_level' => self::STABILITY_STABLE,
                'authority_manifest' => 'worker_protocol',
                'requires_protocol_header' => 'X-Durable-Workflow-Protocol-Version',
                'breaking_change_release' => 'major',
                'notes' => 'Includes the `worker_sessions` and `local_activities` runtime contracts published under `worker_protocol.server_capabilities` from `/api/cluster/info`. The native Server\'s `worker_protocol` holds only `version`, `server_capabilities`, and `negotiation`. PHP Server 2.x also published `external_execution_surface_contract`, `external_executor_config_contract`, `invocable_carrier_contract`, `external_task_input_contract`, and `external_task_result_contract`; the native Server publishes none of them. The `negotiation` block states the default admission the native Server advertises in `worker_protocol.version` and `worker_protocol.negotiation`. Each nested contract carries its own schema/version and may evolve independently per its own contract rules.',
                'negotiation' => self::workerProtocolNegotiation(),
            ],
            'cli_json' => [
                'description' => 'The `--output=json` and `--output=jsonl` shapes emitted by the `dw` CLI. This is the contract that automation, agents, and operator scripts depend on.',
                'stability_level' => self::STABILITY_STABLE,
                'authority_manifest' => 'cli_reference',
                'breaking_change_release' => 'major',
                'notes' => 'The human-readable `--output=table` form is documentation, not contract. JSON exit codes and JSON field names are the durable surface.',
            ],
            'waterline_api' => [
                'description' => 'Waterline observability HTTP API at `/waterline/api/v2/*`, the engine-source contract, and the Waterline operator dashboard JSON shapes.',
                'stability_level' => self::STABILITY_STABLE,
                'authority_manifest' => 'waterline_operator_api',
                'breaking_change_release' => 'major',
                'notes' => 'Waterline must match the workflow package major version. See the Waterline ↔ Workflow compatibility matrix.',
            ],
            'official_sdks' => [
                'description' => 'The first-party framework-neutral SDKs distributed by the project: the Go `go.durable-workflow.com/sdk` module, PHP `durable-workflow/sdk`, the `durable_workflow` Python SDK, the `durable-workflow` Rust SDK, and the TypeScript `@durable-workflow/sdk` npm package.',
                'stability_level' => self::STABILITY_STABLE,
                'authority_manifest' => 'client_compatibility',
                'breaking_change_release' => 'major',
                'notes' => 'Each SDK\'s public surface is governed by its own per-package stability document. Per-package documents must defer to this contract; disagreements are bugs in the per-package document.',
                'per_package_contracts' => [
                    'go_sdk' => 'README.md in `durable-workflow/sdk-go`',
                    'php_sdk' => 'README.md and composer metadata in `durable-workflow/sdk-php`',
                    'python_sdk' => 'README.md in `durable-workflow/sdk-python`',
                    'rust_sdk' => 'README.md and `[package.metadata.durable-workflow]` in `durable-workflow/sdk-rust`',
                    'typescript_sdk' => 'README.md and `package.json` in `durable-workflow/sdk-typescript`',
                ],
                'package_compatibility' => [
                    'go_sdk' => [
                        'package' => 'go.durable-workflow.com/sdk',
                        'registry' => 'go-module-proxy',
                        'client_compatibility_key' => 'sdk-go',
                    ],
                    'php_sdk' => [
                        'package' => 'durable-workflow/sdk',
                        'registry' => 'packagist',
                        'client_compatibility_key' => 'sdk-php',
                    ],
                    'python_sdk' => [
                        'package' => 'durable-workflow',
                        'registry' => 'pypi',
                        'client_compatibility_key' => 'sdk-python',
                    ],
                    'rust_sdk' => [
                        'package' => 'durable-workflow',
                        'registry' => 'crates.io',
                        'client_compatibility_key' => 'sdk-rust',
                    ],
                    'typescript_sdk' => [
                        'package' => '@durable-workflow/sdk',
                        'registry' => 'npm',
                        'client_compatibility_key' => 'sdk-typescript',
                    ],
                ],
                'package_compatibility_rule' => 'Each official SDK ships on its own semver line; there is no shared product-train version. A Server publishes the SDK versions it supports in `client_compatibility.clients.<client_compatibility_key>.supported_versions` from `GET /api/cluster/info`, and the newest release of each SDK is listed in https://durable-workflow.com/stable-releases.json. This contract does not pin SDK versions.',
            ],
            'history_event_wire_formats' => [
                'description' => 'The persisted shape of every row in `workflow_history_events` and `workflow_schedule_history_events`. Once a workflow writes an event, every future SDK that replays that workflow must decode the same field set.',
                'stability_level' => self::STABILITY_FROZEN,
                'authority_manifest' => 'history_event_payload_contract',
                'breaking_change_release' => 'parallel_primitive_only',
                'notes' => 'Renaming, removing, or repurposing a field on any published event is a protocol break regardless of whether the producing PHP class is `@internal`. Treat any new shape as a parallel primitive with a new event type name. The frozen field tables in workflow `docs/api-stability.md` are the per-event source of truth.',
            ],
            'cluster_info_manifests' => [
                'description' => 'The protocol manifests published by `GET /api/cluster/info` itself: `client_compatibility`, `control_plane`, `worker_protocol`, `auth_composition_contract`, `principal_attribution_contract`, `service_catalog_read_contract`, `nexus_contract`, and `message_streams_contract`. The `cluster_info_envelope` schema in the platform protocol spec catalog pins the envelope that carries them.',
                'stability_level' => self::STABILITY_STABLE,
                'authority_manifest' => 'cluster_info',
                'breaking_change_release' => 'major',
                'notes' => 'Each nested manifest carries its own `version` and evolves under its own contract rules; every manifest except `control_plane` and `worker_protocol` also carries its own `schema`. The manifest keys themselves are stable: removing or renaming a published key is a major change. New manifest keys may be added additively in a minor release without bumping `cluster_info_manifests`. This contract, the platform protocol spec catalog, and the platform conformance suite are not cluster info members; each is published on the docs site.',
            ],
        ];
    }

    /**
     * @return array{
     *     advertised_version_path: string,
     *     default_advertised_version: string,
     *     request_header_rule: string,
     *     accepted_request_versions_by_default: list<string>,
     *     response_version: string,
     *     fail_closed_on: list<string>
     * }
     */
    private static function workerProtocolNegotiation(): array
    {
        [$major, $minor] = array_map('intval', explode('.', self::NATIVE_SERVER_WORKER_PROTOCOL_VERSION, 2));
        $acceptedVersions = [];

        for ($candidateMinor = 0; $candidateMinor <= $minor; $candidateMinor++) {
            $acceptedVersions[] = sprintf('%d.%d', $major, $candidateMinor);
        }

        return [
            'advertised_version_path' => 'worker_protocol.version',
            'default_advertised_version' => self::NATIVE_SERVER_WORKER_PROTOCOL_VERSION,
            'request_header_rule' => 'same_major_and_minor_less_than_or_equal_to_advertised',
            'accepted_request_versions_by_default' => $acceptedVersions,
            'response_version' => 'advertised_version',
            'fail_closed_on' => [
                'missing_header',
                'malformed_version',
                'different_major',
                'minor_greater_than_advertised',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function releaseCheck(): array
    {
        return [
            'description' => 'Workflow and docs-site CI run the machine checks below; release reviewers confirm editorial alignment before publish.',
            'gates' => [
                'mirror_matches_workflow_manifest' => 'Docs CI verifies that `static/compatibility-contract.json` is byte-identical to `resources/compatibility-contract.json` on the main branch of `durable-workflow/workflow`; workflow CI verifies that file against `SurfaceStabilityContract::MIRROR_SHA256`.',
                'protocol_spec_surface_families_declared' => 'Docs CI verifies that every entry in the platform protocol spec catalog names a surface family declared in this manifest.',
                'worker_protocol_negotiation_aligned' => 'Docs CI verifies that the published worker-protocol OpenAPI document advertises the default version, accepted request versions, and fail-closed conditions in `surface_families.worker_protocol.negotiation`.',
                'docs_authority_aligned' => 'Release reviewers confirm docs/compatibility.md lists every surface family in this manifest with the same stability level.',
                'install_docs_aligned' => 'Release reviewers confirm the docs-site quickstart (docs/quickstart.md), the install sections of the SDK guides under docs/polyglot/, and package install snippets do not claim a stability level different from the one this manifest assigns to the relevant SDK.',
                'package_metadata_aligned' => 'Release reviewers confirm package prerelease tags match the `stability_level` for the SDK family they belong to.',
                'release_notes_aligned' => 'Release reviewers confirm release notes do not introduce stability claims that contradict this manifest.',
            ],
            'enforcement' => [
                'machine' => 'Workflow CI pins `resources/compatibility-contract.json` to `SurfaceStabilityContract::MIRROR_SHA256`. Docs-site CI compares every workflow contract mirror under `static/` byte for byte with the workflow main branch, checks that the protocol spec catalog names only declared surface families, and checks the worker-protocol OpenAPI negotiation against this manifest. None of these checks read editorial Markdown.',
                'human' => 'Release reviewers confirm docs_authority_aligned, install_docs_aligned, package_metadata_aligned, and release_notes_aligned before tagging; no script performs those editorial checks.',
                'machine_commands' => [
                    'durable-workflow/workflow: vendor/bin/phpunit tests/Unit/V2/SurfaceStabilityContractTest.php',
                    'durable-workflow/durable-workflow.github.io: node scripts/check-workflow-contract-mirrors.js <workflow checkout>',
                    'durable-workflow/durable-workflow.github.io: node scripts/check-platform-protocol-specs.js',
                    'durable-workflow/durable-workflow.github.io: node scripts/check-worker-openapi-version.test.js',
                ],
                'machine_checks' => [
                    'mirror_matches_workflow_manifest',
                    'protocol_spec_surface_families_declared',
                    'worker_protocol_negotiation_aligned',
                ],
                'markdown_sources_checked' => [],
                'human_checks' => [
                    'docs_authority_aligned',
                    'install_docs_aligned',
                    'package_metadata_aligned',
                    'release_notes_aligned',
                ],
            ],
        ];
    }
}
