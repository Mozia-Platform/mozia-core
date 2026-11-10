<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * REL-05: Dashboard registration answers only when the deployment enabled it.
 *
 * A plain 404 when it is off, the same answer as a route that does not exist, so a closed
 * install does not advertise a switch. The check is server-side and on both the form and
 * the endpoint, so hiding the link in the UI is never the only thing standing in the way.
 */
class EnsureRegistrationEnabled
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('mozia.registration.enabled', false), 404);

        return $next($request);
    }
}
