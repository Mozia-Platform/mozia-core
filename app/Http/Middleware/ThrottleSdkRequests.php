<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * F5: the authenticated SDK budget (the `sdk` limiter), applied AFTER authentication.
 *
 * This delegates to Laravel's ThrottleRequests, so the 429, Retry-After and X-RateLimit-*
 * headers are exactly the framework's. It deliberately does NOT extend it, and the alias
 * is not `throttle:sdk`: the router sorts route middleware by the kernel's priority list,
 * where ThrottleRequests -- and every subclass of it -- ranks ahead of SubstituteBindings,
 * so it was hoisted in front of `mozia.app-auth` whatever order the route file declared.
 * The limiter then ran with no principal and keyed every caller of an app, including
 * unauthenticated ones, into one shared bucket. bootstrap/app.php gives this class its own
 * slot in the priority list: after both SDK auth middleware, before SubstituteBindings.
 */
class ThrottleSdkRequests
{
    public function __construct(protected ThrottleRequests $throttle) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $this->throttle->handle($request, $next, 'sdk');
    }
}
