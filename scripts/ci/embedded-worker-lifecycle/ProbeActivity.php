<?php

declare(strict_types=1);

namespace App\EmbeddedLifecycle;

use RuntimeException;
use Workflow\Exceptions\NonRetryableException;
use Workflow\V2\Activity;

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

    private function observe(string $directory, array $report): void
    {
        file_put_contents(
            $directory . '/callback.jsonl',
            json_encode($report + ['observed_ns' => hrtime(true)], JSON_THROW_ON_ERROR) . PHP_EOL,
            FILE_APPEND | LOCK_EX,
        );
    }
}
