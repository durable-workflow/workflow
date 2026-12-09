<?php

declare(strict_types=1);

namespace Workflow\Auth;

use Illuminate\Support\Facades\Log;

/**
 * The configured webhook authentication method. Webhook routes fail closed:
 * when no method is configured they refuse every request with 503 instead of
 * accepting it unauthenticated. An application that wants unauthenticated
 * webhooks sets the method to "none" explicitly.
 *
 * @internal
 */
final class WebhookAuthMethod
{
    private static bool $reported = false;

    public static function configured(): string
    {
        $method = config('workflows.webhook_auth.method');

        if (! is_string($method) || trim($method) === '') {
            if (! self::$reported) {
                self::$reported = true;
                Log::error('Durable Workflow webhook request refused: no webhook authentication method is configured. '
                    . 'Set DW_WEBHOOKS_AUTH_METHOD to token, signature or custom, or to none to accept unauthenticated requests.');
            }

            abort(503, 'Webhook authentication is not configured.');
        }

        return $method;
    }
}
