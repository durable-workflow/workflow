<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use LogicException;
use WeakMap;
use Workflow\V2\Models\ActivityAttempt;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;

/** @internal The proof exists only for the lifetime of a queued worker's execution. */
final class ActivityEffectAttempt
{
    public const PURPOSE = 'embedded_activity_effect_v1';

    /**
     * @var WeakMap<self, string>|null
     */
    private static ?WeakMap $proofs = null;

    private function __construct(
        public readonly string $namespace,
        public readonly string $instanceId,
        public readonly string $runId,
        public readonly string $executionId,
        public readonly string $taskId,
        public readonly string $attemptId,
        public readonly int $attemptNumber,
        public readonly string $owner,
        public readonly int $expiresAt,
        public readonly string $consumer,
    ) {
    }

    /**
     * @return array{}
     */
    public function __debugInfo(): array
    {
        return [];
    }

    public function __serialize(): array
    {
        throw new LogicException('Activity attempt capabilities cannot be serialized.');
    }

    public function __unserialize(array $data): void
    {
        throw new LogicException('Activity attempt capabilities cannot be unserialized.');
    }

    private function __clone(): void
    {
    }

    public static function issue(
        WorkflowRun $run,
        ActivityExecution $execution,
        WorkflowTask $task,
        string $attemptId,
        int $attemptNumber,
        string $owner,
        int $expiresAt,
        string $consumer,
    ): self {
        $permit = new self(
            NamespaceScope::canonical($run->namespace),
            $run->workflow_instance_id,
            $run->id,
            $execution->id,
            $task->id,
            $attemptId,
            $attemptNumber,
            $owner,
            $expiresAt,
            $consumer,
        );
        self::$proofs ??= new WeakMap();
        self::$proofs[$permit] = random_bytes(32);

        return $permit;
    }

    /**
     * @return array{effect_capability_verifier: string, effect_capability_expires_at: int}
     */
    public function verifierFields(): array
    {
        $proof = self::$proofs[$this] ?? null;
        if ($proof === null) {
            throw new LogicException('The activity attempt capability has expired.');
        }

        return [
            'effect_capability_verifier' => $this->verifier($proof),
            'effect_capability_expires_at' => $this->expiresAt,
        ];
    }

    public function matchesVerifier(ActivityAttempt $attempt, int $now): bool
    {
        $proof = self::$proofs[$this] ?? null;
        $verifier = $attempt->getRawOriginal('effect_capability_verifier');

        return $proof !== null && $now < $this->expiresAt
            && $attempt->effect_capability_expires_at === $this->expiresAt
            && is_string($verifier) && hash_equals($this->verifier($proof), $verifier);
    }

    public function forget(): void
    {
        if (self::$proofs !== null) {
            unset(self::$proofs[$this]);
        }
    }

    private function verifier(string $proof): string
    {
        $context = hash_init('sha256');
        foreach ([
            self::PURPOSE,
            $this->namespace,
            $this->instanceId,
            $this->runId,
            $this->executionId,
            $this->taskId,
            $this->attemptId,
            (string) $this->attemptNumber,
            $this->owner,
            (string) $this->expiresAt,
            $proof,
        ] as $field) {
            hash_update($context, pack('N', strlen($field)) . $field);
        }

        return hash_final($context);
    }
}
