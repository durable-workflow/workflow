<?php

declare(strict_types=1);

namespace Workflow\V2\Support;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applied to every route V2\Webhooks::routes() registers. A route without a
 * reviewed WebhookRoutePolicy row is refused before its handler runs, so a new
 * webhook operation cannot ship without a declared policy. The handler still
 * authenticates the request and checks its own proof.
 *
 * @internal
 */
final class EnforceWebhookRoutePolicy
{
    public function handle(Request $request, Closure $next): Response
    {
        if (WebhookRoutePolicy::rowFor($request->route()?->getName()) === null) {
            abort(403, 'This webhook route has no declared authorization policy.');
        }

        return $next($request);
    }
}
