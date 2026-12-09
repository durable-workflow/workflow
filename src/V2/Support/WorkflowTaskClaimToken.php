<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

/**
 * Opaque per-claim credential for remote workflow-task settlement.
 *
 * A task's lease owner appears in run views and history exports, so it does
 * not prove that a request comes from the worker that claimed the task. A
 * remote worker receives this token only in the successful claim response. It
 * is derived from the task id and the claimed attempt number with an
 * application-key-derived HMAC key, so it is never stored and cannot appear in
 * status, history, or refusal projections. Each claim increments the attempt,
 * so each claim gets a distinct token. Trusted in-process callers do not use it.
 *
 * @internal
 */
final class WorkflowTaskClaimToken
{
    private const KEY_CONTEXT = 'durable-workflow/v2/workflow-task-claim-token/v1';

    public static function canIssue(): bool
    {
        return self::key() !== null;
    }

    public static function issue(string $taskId, int $attempt): ?string
    {
        $key = self::key();

        if ($key === null || $taskId === '' || $attempt < 1) {
            return null;
        }

        return rtrim(strtr(base64_encode(hash_hmac('sha256', $taskId . "\n" . $attempt, $key, true)), '+/', '-_'), '=');
    }

    public static function matches(string $taskId, int $attempt, ?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }

        $expected = self::issue($taskId, $attempt);

        return $expected !== null && hash_equals($expected, $token);
    }

    private static function key(): ?string
    {
        $appKey = config('app.key');

        if (! is_string($appKey) || $appKey === '') {
            return null;
        }

        if (str_starts_with($appKey, 'base64:')) {
            $decoded = base64_decode(substr($appKey, 7), true);

            if ($decoded === false || $decoded === '') {
                return null;
            }

            $appKey = $decoded;
        }

        return hash_hmac('sha256', self::KEY_CONTEXT, $appKey, true);
    }
}
