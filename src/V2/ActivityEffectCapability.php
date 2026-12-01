<?php

declare(strict_types=1);

namespace Workflow\V2;

use LogicException;
use WeakReference;
use Workflow\V2\Jobs\RunActivityTask;

/** @experimental In-process authority bound to the current queued activity handler. */
final class ActivityEffectCapability
{
    /**
     * @var WeakReference<Activity>
     */
    private readonly WeakReference $activity;

    /**
     * @internal Only the exact handle registered by the worker can admit an effect.
     */
    public function __construct(Activity $activity)
    {
        $this->activity = WeakReference::create($activity);
    }

    /**
     * @return array{}
     */
    public function __debugInfo(): array
    {
        return [];
    }

    public function __serialize(): array
    {
        throw new LogicException('Activity effect capabilities cannot be serialized.');
    }

    public function __unserialize(array $data): void
    {
        throw new LogicException('Activity effect capabilities cannot be unserialized.');
    }

    private function __clone(): void
    {
    }

    public function admit(string $effectKey, mixed $intent): ActivityEffectResult
    {
        $activity = $this->activity->get();
        if ($activity === null) {
            return new ActivityEffectResult('unavailable');
        }

        return RunActivityTask::admitEffect($activity, $this, $effectKey, $intent);
    }
}
