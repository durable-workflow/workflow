<?php

declare(strict_types=1);

namespace Tests\Fixtures\V2;

use function Workflow\V2\activity;
use Workflow\V2\Exceptions\RestoredWorkflowException;
use Workflow\V2\Workflow;

final class TestPortableActivityCausesWorkflow extends Workflow
{
    public static int $calls = 0;

    public ?int $result = null;

    /**
     * @var array<string, mixed>
     */
    public array $failure = [];

    public function handle(array $input): int
    {
        ++self::$calls;

        try {
            activity('settle', $input);
        } catch (RestoredWorkflowException $exception) {
            $this->failure = $exception->failurePayload();
        }

        return $this->result = 7;
    }
}
