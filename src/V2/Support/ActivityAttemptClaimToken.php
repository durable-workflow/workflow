<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

/**
 * Opaque per-claim credential for remote activity-attempt settlement.
 *
 * A remote worker receives the token only in the successful claim response.
 * It is derived from the attempt id with an application-key-derived HMAC key,
 * so it is never stored and cannot appear in status, history, or refusal
 * projections. Each claim creates a new attempt id, so each claim gets a
 * distinct token. Trusted in-process callers do not use it.
 *
 * @internal
 */
final class ActivityAttemptClaimToken
{
    private const KEY_CONTEXT = 'durable-workflow/v2/activity-attempt-claim-token/v1';

    public static function canIssue(): bool
    {
        return self::key() !== null;
    }

    public static function issue(string $attemptId): ?string
    {
        $key = self::key();

        if ($key === null || $attemptId === '') {
            return null;
        }

        return rtrim(strtr(base64_encode(hash_hmac('sha256', $attemptId, $key, true)), '+/', '-_'), '=');
    }

    public static function matches(string $attemptId, ?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }

        $expected = self::issue($attemptId);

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
