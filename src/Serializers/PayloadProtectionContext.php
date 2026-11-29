<?php

declare(strict_types=1);

namespace Workflow\Serializers;

use InvalidArgumentException;

final class PayloadProtectionContext
{
    private const BOUNDARIES = [
        'workflow_input', 'workflow_result', 'activity_input', 'activity_result', 'signal_input',
        'update_input', 'update_result', 'query_input', 'query_result', 'side_effect_result',
    ];

    public function __construct(
        public readonly string $namespace,
        public readonly string $boundary,
    ) {
        if ($namespace === '' || strlen($namespace) > 0xffffffff || preg_match('//u', $namespace) !== 1) {
            throw new InvalidArgumentException('Payload protection requires an authoritative UTF-8 namespace.');
        }
        if (! in_array($boundary, self::BOUNDARIES, true)) {
            throw new InvalidArgumentException('Unsupported payload protection boundary.');
        }
    }

    /**
     * @internal
     */
    public function authenticatedData(string $algorithm, string $keyId): string
    {
        $data = "durable-workflow.payload-protection\0\x01";
        foreach ([$algorithm, $keyId, $this->namespace, $this->boundary] as $field) {
            $data .= pack('N', strlen($field)) . $field;
        }

        return $data;
    }
}
