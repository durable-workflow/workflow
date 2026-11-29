<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use RuntimeException;
use Workflow\QueryMethod;
use Workflow\Serializers\AvroBinaryValue;
use Workflow\UpdateMethod;
use Workflow\UpdateValidator;
use Workflow\V2\Attributes\Signal;
use function Workflow\V2\sideEffect;
use function Workflow\V2\signal;
use Workflow\V2\Workflow;

#[Signal('finish')]
final class TestProtectedUpdateWorkflow extends Workflow
{
    private string $ready = '';

    /**
     * @var list<string>
     */
    private array $messages = [];

    public function handle(bool $withSideEffect = true): array
    {
        $this->ready = $withSideEffect ? sideEffect(static fn (): string => 'ready') : 'ready';
        signal('finish');

        return $this->messages;
    }

    #[QueryMethod]
    public function preview(array $context): array
    {
        return [$this->ready, $this->messages, $context];
    }

    #[UpdateValidator('record')]
    public function validateRecord(string $message, int $quantity): void
    {
        if ($this->ready !== 'ready' || in_array($message, $this->messages, true) || $quantity > 0) {
            throw new RuntimeException('Rejected synthetic value ' . $message);
        }
    }

    #[UpdateMethod('record')]
    public function record(string $message, int $quantity): array
    {
        $this->messages[] = $message;

        return [$message, $quantity, AvroBinaryValue::fromBytes("\x00\xff"), null];
    }

    #[UpdateMethod('large-result')]
    public function largeResult(string $message): string
    {
        $this->messages[] = $message;

        return str_repeat($message, 100);
    }
}
