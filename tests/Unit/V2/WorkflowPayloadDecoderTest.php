<?php

declare(strict_types=1);

namespace Tests\Unit\V2;

use Illuminate\Support\Facades\Log;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use UnexpectedValueException;
use Workflow\Serializers\CodecDecodeException;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\V2\Exceptions\WorkflowPayloadDecodeException;
use Workflow\V2\Models\WorkflowCommand;
use Workflow\V2\Models\WorkflowUpdate;
use Workflow\V2\Support\WorkflowPayloadDecoder;

final class WorkflowPayloadDecoderTest extends TestCase
{
    #[DataProvider('payloadFailures')]
    public function testCommandArgumentFailuresKeepCommandIdentityWithoutPayloadBytes(
        string $payload,
        string $exceptionClass,
        string $codecError,
    ): void {
        $command = new class() extends WorkflowCommand {
            public string $decoderException;

            public function payloadArguments(): array
            {
                throw new ($this->decoderException)('Cannot decode ' . $this->payload);
            }
        };
        $command->decoderException = $exceptionClass;
        $command->forceFill([
            'id' => 'command-1',
            'workflow_instance_id' => 'workflow-1',
            'workflow_run_id' => 'run-1',
            'payload_codec' => 'avro',
            'payload' => $payload,
        ]);

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(static fn (string $message, array $context): bool =>
                $message === 'Workflow payload decode failed.'
                && $context === [
                    'receiver_name' => 'signal',
                    'workflow_command_id' => 'command-1',
                    'workflow_id' => 'workflow-1',
                    'run_id' => 'run-1',
                    'codec' => 'avro',
                    'exception_type' => $exceptionClass,
                    'codec_error' => $codecError,
                ]);

        try {
            WorkflowPayloadDecoder::commandArguments($command, [
                'receiver_name' => 'signal',
                'payload_head' => $payload,
            ]);
            self::fail('Expected the command payload failure to be wrapped.');
        } catch (WorkflowPayloadDecodeException $exception) {
            self::assertSame('command-1', $exception->context['workflow_command_id']);
            self::assertSame($payload, $command->payload);
            $this->assertValueFree($exception, $payload, $codecError);
        }
    }

    #[DataProvider('payloadFailures')]
    public function testCommandTargetFailuresRetainTheRequestedReceiverContext(
        string $payload,
        string $exceptionClass,
        string $codecError,
    ): void {
        $command = new class() extends WorkflowCommand {
            public string $decoderException;

            public function targetName(): ?string
            {
                throw new ($this->decoderException)('Cannot decode ' . $this->payload);
            }
        };
        $command->decoderException = $exceptionClass;
        $command->forceFill([
            'id' => 'command-2',
            'workflow_instance_id' => 'workflow-2',
            'workflow_run_id' => 'run-2',
            'payload_codec' => 'avro',
            'payload' => $payload,
        ]);

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(static fn (string $message, array $context): bool =>
                $message === 'Workflow payload decode failed.'
                && ($context['receiver_name'] ?? null) === 'signal target'
                && ($context['workflow_command_id'] ?? null) === 'command-2'
                && ($context['exception_type'] ?? null) === $exceptionClass
                && ($context['codec_error'] ?? null) === $codecError
                && ! array_key_exists('payload_head', $context)
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), $payload));

        try {
            WorkflowPayloadDecoder::commandTargetName($command, [
                'receiver_name' => 'signal target',
            ]);
            self::fail('Expected the target-name failure to be wrapped.');
        } catch (WorkflowPayloadDecodeException $exception) {
            self::assertStringContainsString('signal target', $exception->getMessage());
            $this->assertValueFree($exception, $payload, $codecError);
        }
    }

    #[DataProvider('payloadFailures')]
    public function testUpdateArgumentFailuresIncludeUpdateAndWorkflowIdentity(
        string $payload,
        string $exceptionClass,
        string $codecError,
    ): void {
        $update = new class() extends WorkflowUpdate {
            public string $decoderException;

            public function updateArguments(): array
            {
                throw new ($this->decoderException)('Cannot decode ' . $this->arguments);
            }
        };
        $update->decoderException = $exceptionClass;
        $update->forceFill([
            'id' => 'update-1',
            'workflow_command_id' => 'command-3',
            'workflow_instance_id' => 'workflow-3',
            'workflow_run_id' => 'run-3',
            'update_name' => 'approve',
            'payload_codec' => 'avro',
            'arguments' => $payload,
        ]);

        Log::shouldReceive('warning')
            ->once()
            ->withArgs(static fn (string $message, array $context): bool =>
                $message === 'Workflow payload decode failed.'
                && ($context['update_id'] ?? null) === 'update-1'
                && ($context['workflow_command_id'] ?? null) === 'command-3'
                && ($context['workflow_id'] ?? null) === 'workflow-3'
                && ($context['run_id'] ?? null) === 'run-3'
                && ($context['update_name'] ?? null) === 'approve'
                && ($context['codec'] ?? null) === 'avro'
                && ($context['exception_type'] ?? null) === $exceptionClass
                && ($context['codec_error'] ?? null) === $codecError
                && ! array_key_exists('payload_head', $context)
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), $payload));

        try {
            WorkflowPayloadDecoder::updateArguments($update, [
                'receiver_name' => 'update',
            ]);
            self::fail('Expected the update payload failure to be wrapped.');
        } catch (WorkflowPayloadDecodeException $exception) {
            self::assertSame('approve', $exception->context['update_name']);
            $this->assertValueFree($exception, $payload, $codecError);
        }
    }

    public function testSerializedAvroFailureIsValueFree(): void
    {
        $payload = '{"private_value":"synthetic label"}';
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(static fn (string $message, array $context): bool =>
                $message === 'Workflow payload decode failed.'
                && ($context['exception_type'] ?? null) === CodecDecodeException::class
                && ($context['codec_error'] ?? null) === 'invalid_avro_payload'
                && ($context['history_sequence'] ?? null) === 4
                && ! array_key_exists('payload_head', $context)
                && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'synthetic label'));

        try {
            WorkflowPayloadDecoder::unserializeWithRun($payload, null, [
                'history_sequence' => 4,
            ]);
            self::fail('Expected the Avro failure to be wrapped.');
        } catch (WorkflowPayloadDecodeException $exception) {
            $this->assertValueFree($exception, 'synthetic label', 'invalid_avro_payload');
        }
    }

    public static function payloadFailures(): iterable
    {
        yield 'unprotected' => ['synthetic plaintext value', UnexpectedValueException::class, 'payload_decode_failed'];
        yield 'protected' => [
            'synthetic protected envelope bytes',
            PayloadProtectionException::class,
            'protected_payload_decode_failed',
        ];
    }

    protected function getPackageProviders($app): array
    {
        return [\Workflow\Providers\WorkflowServiceProvider::class];
    }

    private function assertValueFree(
        WorkflowPayloadDecodeException $exception,
        string $payload,
        string $codecError
    ): void {
        self::assertSame($codecError, $exception->context['codec_error']);
        self::assertArrayNotHasKey('payload_head', $exception->context);
        self::assertStringNotContainsString($payload, json_encode($exception->context, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($payload, $exception->getMessage());
        self::assertNull($exception->getPrevious());
    }
}
