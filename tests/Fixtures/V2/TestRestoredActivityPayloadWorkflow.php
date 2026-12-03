<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use LogicException;
use Workflow\Serializers\AvroMapValue;
use function Workflow\V2\activity;
use Workflow\V2\Workflow;

final class TestRestoredActivityPayloadWorkflow extends Workflow
{
    public function handle(): array
    {
        $result = activity(TestGreetingActivity::class, 'fixture');
        if (! $result instanceof AvroMapValue) {
            throw new LogicException('The restored payload lost its original Avro map kind.');
        }

        return $result->pairs;
    }
}
