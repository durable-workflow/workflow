<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use LogicException;
use Workflow\Serializers\AvroBinaryValue;
use Workflow\Serializers\PayloadProtectionException;
use Workflow\V2\Activity;

final class TestProtectedPayloadActivity extends Activity
{
    public static int $invocations = 0;

    public function handle(string $input, AvroBinaryValue $bytes): array
    {
        ++self::$invocations;
        if ($this->heartbeatResumeVersion() !== null) {
            throw new LogicException('Protected activity unexpectedly advertised plaintext checkpoints.');
        }
        $this->heartbeat();
        try {
            $this->heartbeat([
                'details' => [
                    'value' => $input,
                ],
            ]);
            throw new LogicException('Protected activity unexpectedly accepted heartbeat details.');
        } catch (PayloadProtectionException $exception) {
            if ($exception->getMessage() !== 'payload_envelope_unsupported') {
                throw $exception;
            }
        }
        if (self::$invocations === 1) {
            throw new TestProtectedActivityFailure($input);
        }

        return [$input, $bytes, PHP_INT_MIN, null];
    }
}
