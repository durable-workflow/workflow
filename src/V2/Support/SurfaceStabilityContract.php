<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use JsonException;
use RuntimeException;

/**
 * Loader for the platform-wide compatibility and release-authority contract
 * published at https://durable-workflow.com/docs/compatibility/.
 *
 * The doc page is the human-readable authority. The packaged JSON document
 * `resources/compatibility-contract.json` is the same contract in
 * machine-readable form, published byte for byte as
 * https://durable-workflow.com/compatibility-contract.json (the docs-site
 * `static/compatibility-contract.json` mirror). Docs-site CI compares that
 * mirror with this repository's packaged document, so the two cannot drift.
 * The server does not re-export the contract from `GET /api/cluster/info`.
 *
 * The contract describes the platform, whose server is the native Server.
 * `surface_families.worker_protocol.negotiation` therefore states what the
 * native Server advertises, not WorkerProtocolVersion::VERSION: this package
 * can implement newer worker-protocol minors for its own worker bridge before
 * the native Server advertises them.
 *
 * Adding a surface family, changing its stability level, changing the
 * patch/minor/major rules, or changing the diagnostic-vs-guaranteed
 * field rule is a contract change. Bump VERSION and MIRROR_SHA256, then align
 * the packaged JSON document, the docs-site JSON mirror, and the doc page in
 * the same change. Removing a surface family is a major change.
 *
 * @api Stable class surface.
 */
final class SurfaceStabilityContract
{
    public const SCHEMA = 'durable-workflow.v2.surface-stability.contract';

    public const VERSION = 8;

    public const PACKAGE_CONTRACT_PATH = 'resources/compatibility-contract.json';

    public const MIRROR_SHA256 = 'cdfc385cbfe314d44de81e0bdbee3b147aae7dd22cf0275ae2e46406cea47463';

    public const AUTHORITY_URL = 'https://durable-workflow.com/docs/compatibility/';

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
     * @var array<string, mixed>|null
     */
    private static ?array $manifest = null;

    /**
     * @return array<string, mixed>
     */
    public static function manifest(): array
    {
        if (self::$manifest !== null) {
            return self::$manifest;
        }

        $path = dirname(__DIR__, 3) . '/' . self::PACKAGE_CONTRACT_PATH;
        $json = file_get_contents($path);

        if ($json === false) {
            throw new RuntimeException("Surface stability contract is missing at {$path}.");
        }

        if (hash('sha256', $json) !== self::MIRROR_SHA256) {
            throw new RuntimeException('Surface stability contract digest does not match the packaged authority.');
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Surface stability contract is not valid JSON.', 0, $exception);
        }

        if (
            ! is_array($decoded)
            || ($decoded['schema'] ?? null) !== self::SCHEMA
            || ($decoded['version'] ?? null) !== self::VERSION
            || ($decoded['authority_url'] ?? null) !== self::AUTHORITY_URL
        ) {
            throw new RuntimeException('Surface stability contract identity does not match the class contract.');
        }

        self::$manifest = $decoded;

        return self::$manifest;
    }

    /**
     * @return array<int, string>
     */
    public static function stabilityLevelValues(): array
    {
        return self::STABILITY_LEVELS;
    }
}
