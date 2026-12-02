<?php

declare(strict_types=1);

namespace Workflow\V2\Exceptions;

use LogicException;

/** @internal A condition resolution claim could not be tied to the leased task. */
final class ConditionWaitResolutionClockRefused extends LogicException
{
}
