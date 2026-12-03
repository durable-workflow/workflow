<?php

declare(strict_types=1);

namespace App\EmbeddedLifecycle;

use RuntimeException;
use Workflow\Exceptions\NonRetryableException;
use Workflow\V2\Activity;
use Workflow\V2\Enums\HistoryEventType;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Support\RunActivityView;

final class ProbeActivity extends Activity
{
    public function handle(string $case): string
    {
        $directory = getenv('WORKFLOW_LIFECYCLE_PROBE_DIR');
        if (! is_string($directory) || $directory === '') {
            throw new RuntimeException('The lifecycle observer directory is missing.');
        }

        $report = [
            'case' => $case,
            'activity_id' => $this->activityId(),
            'attempt_id' => $this->attemptId(),
            'attempt' => $this->attemptCount(),
        ];
        $this->observe($directory, $report + ['phase' => 'started']);
        if ($case === 'cancel-observation') {
            return $this->observeCancellation($directory, $report);
        }
        $failure = $case === 'terminal-report'
            ? new NonRetryableException('Lifecycle synthetic application failure.')
            : null;

        if ($failure !== null) {
            $this->observe($directory, $report + ['phase' => 'classified_failure']);
        }

        if ($case !== 'after-drain' && $this->attemptCount() === 1) {
            $deadline = hrtime(true) + 20_000_000_000;
            $gate = $directory . '/release-' . $case;
            while (! is_file($gate)) {
                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException('The lifecycle runner did not release the callback.');
                }
                usleep(10_000);
                clearstatcache(true, $gate);
            }
        }

        $this->observe($directory, $report + ['phase' => 'reporting']);
        if ($failure !== null) {
            throw $failure;
        }

        return 'reported:' . $case;
    }

    private function observeCancellation(string $directory, array $report): string
    {
        $deadline = hrtime(true) + 15_000_000_000;
        $requestSeen = false;
        $deliverySeen = false;
        $budget = json_decode((string) file_get_contents($directory . '/observation-budget.json'), true, flags: JSON_THROW_ON_ERROR);
        $connection = 'workflow_lifecycle_observer';
        config(["database.connections.$connection" => array_replace(config('database.connections.sqlite'), [
            'busy_timeout' => $budget['observation_request_timeout_ms'],
        ])]);
        $run = WorkflowRun::on($connection)->findOrFail($this->runId());
        while (hrtime(true) < $deadline) {
            $started = hrtime(true);
            $run = $run->fresh(['historyEvents', 'activityExecutions']);
            $kinds = $run->historyEvents->pluck('event_type');
            if (! $requestSeen && $kinds->contains(HistoryEventType::CooperativeCancellationRequested)) {
                $requestSeen = true;
                $this->observe($directory, $report + ['phase' => 'request_observed']);
            }
            if (! $deliverySeen && $kinds->contains(HistoryEventType::CooperativeCancellationDelivered)) {
                $deliverySeen = true;
                $this->observe($directory, $report + ['phase' => 'delivery_observed']);
            }
            $activity = collect(RunActivityView::activitiesForRun($run, decodePayloads: false))
                ->firstWhere('id', $this->activityId());
            $attempt = collect($activity['attempts'] ?? [])->firstWhere('id', $this->attemptId());
            $requestMs = (hrtime(true) - $started) / 1_000_000;
            if ($requestMs > $budget['observation_request_timeout_ms']) {
                throw new RuntimeException('A cancellation observation query exceeded its declared budget.');
            }
            if ($deliverySeen && ($attempt['cancel_requested'] ?? false) === true
                && ($attempt['can_continue'] ?? true) === false) {
                $this->observe($directory, $report + [
                    'phase' => 'callback_stopped',
                    'cancel_requested' => true,
                    'can_continue' => false,
                    'request_ms' => $requestMs,
                ]);

                return 'observed cancellation';
            }
            usleep($budget['observation_interval_ms'] * 1000);
        }

        throw new RuntimeException('The activity did not observe canonical cancellation.');
    }

    private function observe(string $directory, array $report): void
    {
        file_put_contents(
            $directory . '/callback.jsonl',
            json_encode($report + ['observed_ns' => hrtime(true)], JSON_THROW_ON_ERROR) . PHP_EOL,
            FILE_APPEND | LOCK_EX,
        );
    }
}
