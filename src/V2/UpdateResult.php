<?php

declare(strict_types=1);

namespace Workflow\V2;

use Carbon\CarbonInterface;
use Workflow\V2\Enums\CommandOutcome;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowFailure;
use Workflow\V2\Models\WorkflowUpdate;
use Workflow\V2\Support\RunPayloadProtection;

final class UpdateResult extends CommandResult
{
    public function __construct(
        WorkflowCommand $command,
        private readonly mixed $result = null,
        private readonly ?WorkflowFailure $failure = null,
        private readonly ?WorkflowUpdate $update = null,
        private readonly string $waitFor = 'completed',
        private readonly bool $waitTimedOut = false,
        private readonly ?int $waitTimeoutSeconds = null,
    ) {
        parent::__construct($command);
    }

    public static function fromCommand(
        WorkflowCommand $command,
        mixed $result = null,
        ?WorkflowFailure $failure = null,
        ?WorkflowUpdate $update = null,
        string $waitFor = 'completed',
        bool $waitTimedOut = false,
        ?int $waitTimeoutSeconds = null,
    ): self {
        return new self($command, $result, $failure, $update, $waitFor, $waitTimedOut, $waitTimeoutSeconds);
    }

    public function result(): mixed
    {
        return $this->result;
    }

    /**
     * @return array{codec: string, blob: string}|null
     */
    public function resultEnvelope(): ?array
    {
        return $this->update?->resultEnvelope();
    }

    /**
     * @internal JSON command responses can expose outcome metadata for any run.
     *
     * @return array{result: mixed, result_envelope: array<string, mixed>|null}
     */
    public function operatorResultPayload(): array
    {
        $storedResult = $this->update?->result;
        $protected = $storedResult === null ? null : RunPayloadProtection::operatorPreview(
            RunPayloadProtection::version($this->update?->run),
            $storedResult,
        );

        return [
            'result' => $protected ?? $this->result(),
            'result_envelope' => $protected === null ? $this->resultEnvelope() : null,
        ];
    }

    public function completed(): bool
    {
        return $this->command->outcome === CommandOutcome::UpdateCompleted;
    }

    public function failed(): bool
    {
        return $this->command->outcome === CommandOutcome::UpdateFailed;
    }

    public function failureMessage(): ?string
    {
        return $this->failure?->message;
    }

    /**
     * The validator's message when an update validator rejected the update.
     */
    public function rejectionMessage(): ?string
    {
        if (! $this->rejected()) {
            return null;
        }

        $message = $this->update?->failure_message;

        return is_string($message) && $message !== '' ? $message : null;
    }

    /**
     * True when the update's validator refused it before acceptance.
     */
    public function rejectedByValidator(): bool
    {
        return $this->rejectionReason() === WorkflowStub::UPDATE_VALIDATOR_REJECTED;
    }

    public function failureId(): ?string
    {
        return $this->failure?->id;
    }

    public function updateId(): ?string
    {
        return $this->update?->id;
    }

    public function updateStatus(): ?string
    {
        return $this->update?->status?->value;
    }

    public function updateName(): ?string
    {
        return $this->update?->update_name;
    }

    public function workflowSequence(): ?int
    {
        return $this->update?->workflow_sequence;
    }

    public function acceptedAt(): ?CarbonInterface
    {
        return $this->update?->accepted_at;
    }

    public function appliedAt(): ?CarbonInterface
    {
        return $this->update?->applied_at;
    }

    public function rejectedAt(): ?CarbonInterface
    {
        return $this->update?->rejected_at;
    }

    public function closedAt(): ?CarbonInterface
    {
        return $this->update?->closed_at;
    }

    public function waitFor(): string
    {
        return $this->waitFor;
    }

    public function waitTimedOut(): bool
    {
        return $this->waitTimedOut;
    }

    public function waitTimeoutSeconds(): ?int
    {
        return $this->waitTimeoutSeconds;
    }
}
