<?php

declare(strict_types=1);

namespace Workflow\V2\Exceptions;

use RuntimeException;

/** @internal The targeted repair must roll back before the caller can retry. */
final class WorkflowTaskRepairBusyException extends RuntimeException
{
}
