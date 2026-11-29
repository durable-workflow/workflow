<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use SensitiveParameter;
use Workflow\V2\CommandContext;

/** @internal Prepared payloads for one atomic embedded intake and its transaction retries. */
final class ProtectedSignalWithStart
{
    /**
     * @var array<string, string>
     */
    private array $prepared = [];

    public function __construct(
        public readonly int $version,
        public readonly ?string $namespace,
        public readonly CommandContext $context,
        #[SensitiveParameter] private readonly string $intent,
    ) {
    }

    /**
     * @return array{key_id: string, digest: string}
     */
    public function authenticateIntent(string $codec): array
    {
        return RunPayloadProtection::commandIntent(
            $this->version,
            $this->namespace,
            $codec,
            'signal_input',
            $this->intent
        );
    }

    public function prepare(string $codec, string $boundary, #[SensitiveParameter] array $arguments): string
    {
        $key = $boundary . ':' . $codec . ':' . hash('sha256', CommandIntent::canonical($arguments));
        $stored = $this->prepared[$key] ??= ExternalPayloads::externalizeForNamespace(
            RunPayloadProtection::seal($this->version, $this->namespace, $codec, $boundary, $arguments),
            $codec,
            $this->namespace,
        );
        StructuralLimits::guardPayloadSize($stored);

        return $stored;
    }
}
