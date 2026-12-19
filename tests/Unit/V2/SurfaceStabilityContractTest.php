<?php

declare(strict_types=1);

namespace Tests\Unit\V2;

use PHPUnit\Framework\TestCase;
use Workflow\V2\Support\SurfaceStabilityContract;

/**
 * Pins the platform-wide compatibility and release-authority contract
 * mirrored by `Workflow\V2\Support\SurfaceStabilityContract`. The
 * authority is published at
 * https://durable-workflow.github.io/docs/2.0/compatibility, with the
 * same manifest published as the docs-site JSON mirror. The server does
 * not re-export it from `GET /api/cluster/info`.
 *
 * Adding a surface family, changing a stability level, or changing the
 * patch/minor/major release rules is a contract change. Update the
 * `compatibility.md` page (durable-workflow.github.io), the static
 * `static/compatibility-contract.json` mirror, the per-package
 * `docs/api-stability.md` references, and bump
 * `SurfaceStabilityContract::VERSION` in the same change.
 */
final class SurfaceStabilityContractTest extends TestCase
{
    public function testManifestAdvertisesAuthorityIdentity(): void
    {
        $manifest = SurfaceStabilityContract::manifest();

        $this->assertSame('durable-workflow.v2.surface-stability.contract', $manifest['schema']);
        $this->assertSame(7, $manifest['version']);
        $this->assertSame('https://durable-workflow.github.io/docs/2.0/compatibility', $manifest['authority_url']);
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
            'removing or renaming any `stable` or `frozen` field, route, command, or class',
            $manifest['release_rules']['minor']['forbidden_changes'],
            'minor must explicitly forbid breaking changes to stable/frozen surfaces',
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
            'history event wire formats are frozen for the workflow lifetime',
        );

        $this->assertSame(
            'parallel_primitive_only',
            $manifest['surface_families']['history_event_wire_formats']['breaking_change_release'],
            'frozen wire formats may only break by introducing a parallel primitive with a new type name',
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
            'auth_composition_contract',
            'principal_attribution_contract',
            'service_catalog_read_contract',
            'nexus_contract',
            'message_streams_contract',
        ] as $manifest) {
            $this->assertStringContainsString("`{$manifest}`", $family['description']);
        }

        foreach ([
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

    public function testWorkerProtocolNegotiationIncludesRustProtocolAndFailsClosed(): void
    {
        $manifest = SurfaceStabilityContract::manifest();
        $negotiation = $manifest['surface_families']['worker_protocol']['negotiation'];

        $this->assertSame('worker_protocol.version', $negotiation['advertised_version_path']);
        $this->assertSame('1.23', $negotiation['default_advertised_version']);
        $this->assertSame(
            'same_major_and_minor_less_than_or_equal_to_advertised',
            $negotiation['request_header_rule'],
        );
        $this->assertSame('1.0', $negotiation['accepted_request_versions_by_default'][0]);
        $this->assertContains('1.2', $negotiation['accepted_request_versions_by_default']);
        $this->assertSame('1.19', $negotiation['accepted_request_versions_by_default'][19]);
        $this->assertSame('1.20', $negotiation['accepted_request_versions_by_default'][20]);
        $this->assertSame('1.21', $negotiation['accepted_request_versions_by_default'][21]);
        $this->assertSame('1.22', $negotiation['accepted_request_versions_by_default'][22]);
        $this->assertSame('1.23', $negotiation['accepted_request_versions_by_default'][23]);
        $this->assertSame('advertised_version', $negotiation['response_version']);
        $this->assertSame(
            ['missing_header', 'malformed_version', 'different_major', 'minor_greater_than_advertised'],
            $negotiation['fail_closed_on'],
        );
    }

    public function testOfficialSdkContractIncludesProductTrainPackageAuthorities(): void
    {
        $manifest = SurfaceStabilityContract::manifest();
        $officialSdks = $manifest['surface_families']['official_sdks'];

        $this->assertSame(
            'README.md and composer metadata in `durable-workflow/sdk-php`',
            $officialSdks['per_package_contracts']['php_sdk'],
        );
        $this->assertSame(
            [
                'package' => 'durable-workflow/sdk',
                'release_line' => '2.0.0-rc.5',
                'product_train' => '2.0.0-rc.5',
                'supported_server_versions' => '2.0.0-rc.5',
                'worker_protocol_version' => '1.13',
                'control_plane_version' => '2',
            ],
            $officialSdks['package_compatibility']['php_sdk'],
        );

        $this->assertSame(
            [
                'package' => 'durable-workflow',
                'release_line' => '2.0.0-rc.5',
                'registry_version' => '2.0.0rc5',
                'product_train' => '2.0.0-rc.5',
                'supported_server_versions' => '2.0.0-rc.5',
                'worker_protocol_version' => '1.1',
                'control_plane_version' => '2',
            ],
            $officialSdks['package_compatibility']['python_sdk'],
        );

        $this->assertSame(
            'README.md and `[package.metadata.durable-workflow]` in `durable-workflow/sdk-rust`',
            $officialSdks['per_package_contracts']['rust_sdk'],
        );
        $this->assertSame(
            [
                'package' => 'durable-workflow',
                'release_line' => '2.0.0-rc.5',
                'product_train' => '2.0.0-rc.5',
                'supported_server_versions' => '2.0.0-rc.5',
                'worker_protocol_version' => '1.2',
                'control_plane_version' => '2',
            ],
            $officialSdks['package_compatibility']['rust_sdk'],
        );
    }

    public function testReleaseCheckNamesEnforcementGates(): void
    {
        $manifest = SurfaceStabilityContract::manifest();

        $check = $manifest['release_check'];
        $this->assertArrayHasKey('docs_authority_aligned', $check['gates']);
        $this->assertArrayHasKey('install_docs_aligned', $check['gates']);
        $this->assertArrayHasKey('package_metadata_aligned', $check['gates']);
        $this->assertArrayHasKey('rust_sdk_protocol_authority_aligned', $check['gates']);
        $this->assertArrayHasKey('release_notes_aligned', $check['gates']);

        $this->assertStringContainsString(
            'check-compatibility-authority.js',
            $check['enforcement']['machine'],
            'docs CI must identify the machine compatibility checker',
        );
        $this->assertStringNotContainsString(
            'walks docs/compatibility.md',
            $check['enforcement']['machine'],
            'machine enforcement must not claim prose-coupled compatibility checks',
        );
        $this->assertSame(
            [
                'node scripts/check-compatibility-authority.js',
                'node scripts/check-compatibility-authority.test.js',
            ],
            $check['enforcement']['machine_commands'],
        );
        $this->assertSame(
            [
                'contract_shape_and_identity',
                'composer_prerelease_artifact_tuple',
                'rust_sdk_artifact_release_line',
                'rust_sdk_published_crate_metadata_when_available',
                'worker_protocol_negotiation_contract',
                'worker_protocol_openapi',
                'worker_protocol_asyncapi',
                'rust_sdk_published_crate_workflow_contract',
                'compatibility_page_successor_tuple_rendering',
            ],
            $check['enforcement']['machine_checks'],
        );
        $this->assertSame(
            ['docs/compatibility.md#component-versions (artifact tokens only)'],
            $check['enforcement']['markdown_sources_checked'],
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
    }
}
