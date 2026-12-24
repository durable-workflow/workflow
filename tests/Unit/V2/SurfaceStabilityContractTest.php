<?php

declare(strict_types=1);

namespace Tests\Unit\V2;

use PHPUnit\Framework\TestCase;
use Workflow\V2\Support\SurfaceStabilityContract;
use Workflow\V2\Support\WorkerProtocolVersion;

/**
 * Pins the platform-wide compatibility and release-authority contract
 * loaded by `Workflow\V2\Support\SurfaceStabilityContract`. The
 * authority is published at https://durable-workflow.com/docs/compatibility/,
 * and `resources/compatibility-contract.json` is published byte for byte as
 * the docs-site JSON mirror. The server does not re-export it from
 * `GET /api/cluster/info`.
 *
 * Adding a surface family, changing a stability level, or changing the
 * patch/minor/major release rules is a contract change. Update the packaged
 * JSON document, the `compatibility.md` page (durable-workflow.github.io), the
 * static `static/compatibility-contract.json` mirror, and the per-package
 * `docs/api-stability.md` references, and bump
 * `SurfaceStabilityContract::VERSION` and `MIRROR_SHA256` in the same change.
 */
final class SurfaceStabilityContractTest extends TestCase
{
    public function testManifestAdvertisesAuthorityIdentity(): void
    {
        $manifest = SurfaceStabilityContract::manifest();

        $this->assertSame('durable-workflow.v2.surface-stability.contract', $manifest['schema']);
        $this->assertSame(11, $manifest['version']);
        $this->assertSame('https://durable-workflow.com/docs/compatibility/', $manifest['authority_url']);
    }

    public function testManifestIsThePackagedDocumentPublishedAsTheDocsMirror(): void
    {
        $path = dirname(__DIR__, 3) . '/' . SurfaceStabilityContract::PACKAGE_CONTRACT_PATH;
        $json = file_get_contents($path);

        $this->assertIsString($json);
        $this->assertSame(
            SurfaceStabilityContract::MIRROR_SHA256,
            hash('sha256', $json),
            'Changing the contract requires a new reviewed digest and the same bytes in the docs-site mirror.',
        );
        $this->assertSame(
            json_decode($json, true, 512, JSON_THROW_ON_ERROR),
            SurfaceStabilityContract::manifest(),
        );
    }

    public function testStabilityLevelsCoverFrozenStablePrereleaseExperimental(): void
    {
        $manifest = SurfaceStabilityContract::manifest();

        $this->assertSame(
            ['frozen', 'stable', 'prerelease', 'experimental'],
            array_keys($manifest['stability_levels']),
        );

        foreach ($manifest['stability_levels'] as $level => $definition) {
            $this->assertArrayHasKey('meaning', $definition, "stability level {$level} needs meaning");
            $this->assertArrayHasKey(
                'breaking_change_release',
                $definition,
                "stability level {$level} needs breaking_change_release"
            );
        }
    }

    public function testReleaseRulesNamePatchMinorMajor(): void
    {
        $manifest = SurfaceStabilityContract::manifest();

        $this->assertSame(['patch', 'minor', 'major'], array_keys($manifest['release_rules']));

        $this->assertContains(
            'removing or renaming any `stable` or `frozen` field, route, command, or class',
            $manifest['release_rules']['patch']['forbidden_changes'],
            'patch must explicitly forbid breaking changes to stable/frozen surfaces',
        );

        $this->assertContains(
            'removing or renaming any `stable` field, route, command, or class',
            $manifest['release_rules']['minor']['forbidden_changes'],
            'minor must explicitly forbid breaking changes to stable surfaces',
        );

        $this->assertContains(
            'removing a field of a `frozen` surface, as the meaning of that stability level allows',
            $manifest['release_rules']['minor']['allowed_changes'],
            'a field that no required SDK reads any more may go in a minor release',
        );

        $this->assertContains(
            'removing, renaming, or narrowing a `stable` surface',
            $manifest['release_rules']['major']['allowed_changes'],
            'major is the release that is allowed to remove or narrow a stable surface',
        );
    }

    public function testFieldVisibilityRuleSeparatesGuaranteedFromDiagnosticOnly(): void
    {
        $manifest = SurfaceStabilityContract::manifest();

        $rule = $manifest['field_visibility_rule'];
        $this->assertArrayHasKey('guaranteed_fields', $rule);
        $this->assertArrayHasKey('diagnostic_only_fields', $rule);
        $this->assertArrayHasKey('unknown_field_policy', $rule);

        $this->assertStringContainsString('documented contract', $rule['guaranteed_fields']['definition']);
        $this->assertStringContainsString(
            'must not gate behavior on them',
            $rule['diagnostic_only_fields']['definition'],
        );
    }

    public function testEverySurfaceFamilyHasStabilityAndBreakingChangeRule(): void
    {
        $manifest = SurfaceStabilityContract::manifest();

        $expectedFamilies = [
            'server_api',
            'worker_protocol',
            'cli_json',
            'waterline_api',
            'official_sdks',
            'history_event_wire_formats',
            'cluster_info_manifests',
        ];
        $this->assertSame($expectedFamilies, array_keys($manifest['surface_families']));

        $allowed = SurfaceStabilityContract::stabilityLevelValues();
        foreach ($manifest['surface_families'] as $name => $family) {
            $this->assertArrayHasKey('description', $family, "{$name} needs description");
            $this->assertArrayHasKey('stability_level', $family, "{$name} needs stability_level");
            $this->assertContains(
                $family['stability_level'],
                $allowed,
                "{$name} stability_level must be one of " . implode(', ', $allowed),
            );
            $this->assertArrayHasKey('breaking_change_release', $family, "{$name} needs breaking_change_release");
        }
    }

    public function testHistoryEventWireFormatsAreFrozen(): void
    {
        $manifest = SurfaceStabilityContract::manifest();

        $this->assertSame(
            'frozen',
            $manifest['surface_families']['history_event_wire_formats']['stability_level'],
            'a published event keeps one meaning under its name',
        );

        $this->assertSame(
            'parallel_primitive_only',
            $manifest['surface_families']['history_event_wire_formats']['breaking_change_release'],
            'frozen wire formats may only break by introducing a parallel primitive with a new type name',
        );

        // https://durable-workflow.com/docs/deployment#long-waits says the same.
        $this->assertStringContainsString(
            'An open run goes on after the Server and its SDK are upgraded to the next minor version',
            $manifest['surface_families']['history_event_wire_formats']['description'],
        );
    }

    public function testClusterInfoManifestsNameOnlyTheManifestsTheNativeServerPublishes(): void
    {
        $family = SurfaceStabilityContract::manifest()['surface_families']['cluster_info_manifests'];

        $this->assertSame('cluster_info', $family['authority_manifest']);
        $this->assertSame('major', $family['breaking_change_release']);

        foreach ([
            'client_compatibility',
            'control_plane',
            'worker_protocol',
            'service_catalog_read_contract',
            'message_streams_contract',
        ] as $manifest) {
            $this->assertStringContainsString("`{$manifest}`", $family['description']);
        }

        foreach ([
            'auth_composition_contract',
            'principal_attribution_contract',
            'nexus_contract',
            'coordination_health',
            'surface_stability_contract',
            'platform_protocol_specs',
            'platform_conformance_suite',
        ] as $retired) {
            $this->assertStringNotContainsString(
                "`{$retired}`",
                $family['description'] . ' ' . $family['notes'],
                "the native Server does not publish {$retired} in cluster info",
            );
        }

        $this->assertStringContainsString(
            'removing or renaming a published key is a major change',
            $family['notes'],
        );
        $this->assertStringContainsString('may be added additively', $family['notes']);
    }

    public function testWorkerProtocolNotesNameOnlyTheNativeServerCapabilityContracts(): void
    {
        $family = SurfaceStabilityContract::manifest()['surface_families']['worker_protocol'];

        $this->assertStringContainsString(
            'The native Server\'s `worker_protocol` holds only `version`, `server_capabilities`, and `negotiation`.',
            $family['notes'],
        );
    }

    public function testWorkerProtocolNegotiationStatesTheNativeServerAdmissionAndFailsClosed(): void
    {
        $manifest = SurfaceStabilityContract::manifest();
        $negotiation = $manifest['surface_families']['worker_protocol']['negotiation'];

        $this->assertSame('worker_protocol.version', $negotiation['advertised_version_path']);
        $this->assertSame('1.20', $negotiation['default_advertised_version']);
        $this->assertSame('equal_to_advertised', $negotiation['request_header_rule']);
        $this->assertSame(['1.20'], $negotiation['accepted_request_versions_by_default']);
        $this->assertSame('advertised_version', $negotiation['response_version']);
        $this->assertSame(['missing_header', 'any_other_version'], $negotiation['fail_closed_on']);
    }

    public function testWorkerProtocolNegotiationDoesNotFollowThePackageWorkerProtocolVersion(): void
    {
        $negotiation = SurfaceStabilityContract::manifest()['surface_families']['worker_protocol']['negotiation'];

        // The native Server is the platform's server, so the contract states
        // what it advertises. This package may implement newer minors first.
        $this->assertTrue(
            version_compare($negotiation['default_advertised_version'], WorkerProtocolVersion::VERSION, '<='),
            'the contract must not advertise a worker protocol newer than this package implements',
        );
        $this->assertStringContainsString(
            'The `negotiation` block states the default admission the native Server advertises',
            SurfaceStabilityContract::manifest()['surface_families']['worker_protocol']['notes'],
        );
    }

    public function testOfficialSdkContractPointsAtServerPublishedVersionRanges(): void
    {
        $manifest = SurfaceStabilityContract::manifest();
        $officialSdks = $manifest['surface_families']['official_sdks'];

        $this->assertSame('client_compatibility', $officialSdks['authority_manifest']);
        $this->assertSame(
            'README.md and composer metadata in `durable-workflow/sdk-php`',
            $officialSdks['per_package_contracts']['php_sdk'],
        );
        $this->assertSame(
            'README.md and `[package.metadata.durable-workflow]` in `durable-workflow/sdk-rust`',
            $officialSdks['per_package_contracts']['rust_sdk'],
        );
        $this->assertSame(
            ['go_sdk', 'php_sdk', 'python_sdk', 'rust_sdk', 'typescript_sdk'],
            array_keys($officialSdks['per_package_contracts']),
        );
        $this->assertSame(
            [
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
            $officialSdks['package_compatibility'],
        );

        $rule = $officialSdks['package_compatibility_rule'];
        $this->assertStringContainsString('its own semver line', $rule);
        $this->assertStringContainsString(
            '`client_compatibility.clients.<client_compatibility_key>.supported_versions`',
            $rule,
        );
        $this->assertStringContainsString('https://durable-workflow.com/stable-releases.json', $rule);
        $this->assertStringContainsString('This contract does not pin SDK versions.', $rule);

        foreach ($officialSdks['package_compatibility'] as $sdk => $entry) {
            foreach ([
                'release_line',
                'product_train',
                'supported_server_versions',
                'worker_protocol_version',
            ] as $retired) {
                $this->assertArrayNotHasKey($retired, $entry, "{$sdk} must not pin a shared product-train tuple");
            }
        }
    }

    public function testReleaseCheckDescribesTheChecksThatRun(): void
    {
        $check = SurfaceStabilityContract::manifest()['release_check'];

        $this->assertSame(
            [
                'mirror_matches_workflow_manifest',
                'protocol_spec_surface_families_declared',
                'worker_protocol_negotiation_aligned',
                'docs_authority_aligned',
                'install_docs_aligned',
                'package_metadata_aligned',
                'release_notes_aligned',
            ],
            array_keys($check['gates']),
        );
        $this->assertSame(
            [
                'mirror_matches_workflow_manifest',
                'protocol_spec_surface_families_declared',
                'worker_protocol_negotiation_aligned',
            ],
            $check['enforcement']['machine_checks'],
        );
        $this->assertSame(
            [
                'docs_authority_aligned',
                'install_docs_aligned',
                'package_metadata_aligned',
                'release_notes_aligned',
            ],
            $check['enforcement']['human_checks'],
        );
        $this->assertSame(
            array_keys($check['gates']),
            [...$check['enforcement']['machine_checks'], ...$check['enforcement']['human_checks']],
            'every gate is either a machine check or a human check',
        );
        $this->assertSame(
            [
                'durable-workflow/workflow: vendor/bin/phpunit tests/Unit/V2/SurfaceStabilityContractTest.php',
                'durable-workflow/durable-workflow.github.io: node scripts/check-workflow-contract-mirrors.js <workflow checkout>',
                'durable-workflow/durable-workflow.github.io: node scripts/check-platform-protocol-specs.js',
                'durable-workflow/durable-workflow.github.io: node scripts/check-worker-openapi-version.test.js',
            ],
            $check['enforcement']['machine_commands'],
        );
        $this->assertSame([], $check['enforcement']['markdown_sources_checked']);

        $text = json_encode($check, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(
            'check-compatibility-authority',
            $text,
            'the docs site retired scripts/check-compatibility-authority.js',
        );
    }
}
