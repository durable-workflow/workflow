<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Container\Container;
use Workflow\Serializers\PayloadProtection;
use Workflow\V2\Contracts\PayloadProtectionKeys;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Support\RuntimeObjectFactory;
use Workflow\V2\Support\WorkflowFiberRunner;
use Workflow\V2\Support\WorkflowStep;

final class ProtectedReplayFixture
{
    public static function step(array $fixture): WorkflowStep
    {
        $workflow = $fixture['workflow'];
        $mode = $fixture['protected_payload'];
        $run = new WorkflowRun([
            'id' => 'protected-replay-fixture-run',
            'workflow_instance_id' => 'protected-replay-fixture',
            'workflow_class' => $workflow['type'],
            'payload_codec' => $workflow['payload_codec'],
            'namespace' => $mode['namespace'],
            'payload_protection_version' => $mode['version'],
        ]);

        $app = Container::getInstance();
        // The base consumer must exercise the unchanged runner without the
        // feature's key classes. The recorded ciphertext reaches its decoder.
        if (class_exists(PayloadProtection::class) && interface_exists(PayloadProtectionKeys::class)) {
            $app->instance(PayloadProtectionKeys::class, new class(
                $mode['namespace']
            ) implements PayloadProtectionKeys {
                public function __construct(
                    private readonly string $namespace
                ) {
                }

                public function forNamespace(string $namespace): ?PayloadProtection
                {
                    return $namespace === $this->namespace
                        ? new PayloadProtection([
                            'fixture' => str_repeat('r', 32),
                        ])
                        : null;
                }
            });
        }

        try {
            return (new WorkflowFiberRunner(
                RuntimeObjectFactory::workflow($workflow['type'], $run),
                $workflow['arguments'],
                $workflow['payload_codec'],
                $fixture['history'],
            ))->step();
        } finally {
            $app->forgetInstance(PayloadProtectionKeys::class);
        }
    }
}
