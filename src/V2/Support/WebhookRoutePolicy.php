<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

/**
 * The reviewed authorization policy of every route V2\Webhooks::routes()
 * registers.
 *
 * Every route authenticates with the configured webhook authenticator and is
 * confined to the configured namespace. A route that settles or renews a
 * remote worker's claim also requires the claim token that only the winning
 * claim returned. Task ids, attempt ids and lease owners appear in polls, run
 * views and history, so they are never credentials on their own.
 *
 * EnforceWebhookRoutePolicy refuses any webhook route without a row here, and
 * the route-policy test fails when a registered route and this inventory
 * disagree.
 *
 * @internal
 */
final class WebhookRoutePolicy
{
    public const PROOF_NONE = 'none';

    public const PROOF_WORKFLOW_TASK_CLAIM = 'workflow_task_claim_token';

    public const PROOF_ACTIVITY_ATTEMPT_CLAIM = 'activity_attempt_claim_token';

    /**
     * Route name, or a name prefix ending in ".*" for per-workflow aliases,
     * to the proof its handler requires beyond webhook authentication.
     *
     * @var array<string, string>
     */
    public const ROUTES = [
        'workflows.v2.start.*' => self::PROOF_NONE,
        'workflows.v2.start-signal.*' => self::PROOF_NONE,
        'workflows.v2.control-plane.start' => self::PROOF_NONE,
        'workflows.v2.activity-tasks.poll' => self::PROOF_NONE,
        // A claim creates the attempt and returns its claim token.
        'workflows.v2.activity-tasks.claim' => self::PROOF_NONE,
        'workflows.v2.activity-attempts.status' => self::PROOF_NONE,
        'workflows.v2.activity-attempts.heartbeat' => self::PROOF_ACTIVITY_ATTEMPT_CLAIM,
        'workflows.v2.activity-attempts.complete' => self::PROOF_ACTIVITY_ATTEMPT_CLAIM,
        'workflows.v2.activity-attempts.fail' => self::PROOF_ACTIVITY_ATTEMPT_CLAIM,
        'workflows.v2.workflow-tasks.poll' => self::PROOF_NONE,
        // A claim leases the task and returns its claim token.
        'workflows.v2.workflow-tasks.claim' => self::PROOF_NONE,
        // Reads a run's history, as describe does for any authenticated caller.
        'workflows.v2.workflow-tasks.history' => self::PROOF_NONE,
        // Runs the task in this process under the engine's own claim.
        'workflows.v2.workflow-tasks.execute' => self::PROOF_NONE,
        'workflows.v2.workflow-tasks.complete' => self::PROOF_WORKFLOW_TASK_CLAIM,
        'workflows.v2.workflow-tasks.fail' => self::PROOF_WORKFLOW_TASK_CLAIM,
        'workflows.v2.workflow-tasks.heartbeat' => self::PROOF_WORKFLOW_TASK_CLAIM,
        'workflows.v2.runs.query' => self::PROOF_NONE,
        'workflows.v2.query' => self::PROOF_NONE,
        'workflows.v2.runs.signal' => self::PROOF_NONE,
        'workflows.v2.signal' => self::PROOF_NONE,
        'workflows.v2.runs.update' => self::PROOF_NONE,
        'workflows.v2.update' => self::PROOF_NONE,
        'workflows.v2.runs.update-status' => self::PROOF_NONE,
        'workflows.v2.update-status' => self::PROOF_NONE,
        'workflows.v2.runs.repair' => self::PROOF_NONE,
        'workflows.v2.repair' => self::PROOF_NONE,
        'workflows.v2.runs.cancel' => self::PROOF_NONE,
        'workflows.v2.cancel' => self::PROOF_NONE,
        'workflows.v2.runs.terminate' => self::PROOF_NONE,
        'workflows.v2.terminate' => self::PROOF_NONE,
        'workflows.v2.runs.archive' => self::PROOF_NONE,
        'workflows.v2.archive' => self::PROOF_NONE,
        'workflows.v2.describe' => self::PROOF_NONE,
        'workflows.v2.runs.describe' => self::PROOF_NONE,
        'workflows.v2.task-queues.priority-fairness' => self::PROOF_NONE,
    ];

    /**
     * The inventory row that declares $routeName, or null when none does.
     */
    public static function rowFor(?string $routeName): ?string
    {
        if ($routeName === null || $routeName === '') {
            return null;
        }

        // An application may register the routes inside a named group, which
        // prefixes every name; the reviewed name starts at "workflows.v2.".
        $start = strpos($routeName, 'workflows.v2.');

        if ($start === false) {
            return null;
        }

        $routeName = substr($routeName, $start);

        if (array_key_exists($routeName, self::ROUTES)) {
            return $routeName;
        }

        foreach (array_keys(self::ROUTES) as $row) {
            if (str_ends_with($row, '.*') && str_starts_with($routeName, substr($row, 0, -1))) {
                return $row;
            }
        }

        return null;
    }

    public static function proofFor(?string $routeName): ?string
    {
        $row = self::rowFor($routeName);

        return $row === null ? null : self::ROUTES[$row];
    }
}
