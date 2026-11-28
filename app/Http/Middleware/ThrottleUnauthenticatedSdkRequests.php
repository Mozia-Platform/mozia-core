<?php

namespace App\Http\Middleware;

use App\Support\PrincipalDTO;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\InteractsWithTime;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * F5: the client-address budget for SDK requests that fail authentication.
 *
 * Placed in front of the app's auth middleware (`mozia.app-auth` / `mozia.api-key`). A
 * request counts here only when it comes back without a verified principal -- missing or
 * invalid credentials, a key of another app, an unknown app -- so a credential-less flood
 * never touches any app's authenticated budget.
 *
 * Once a client address is over budget, its next unauthenticated request is answered with
 * 429 RATE_LIMIT instead of 401/403/404. A request from that address that DOES
 * authenticate still goes through: an attacker sharing an address (or IPv6 /64) with a
 * signed-in user cannot lock that user out by failing authentication.
 *
 * bootstrap/app.php puts this class in the middleware priority list ahead of
 * SubstituteBindings, so it also counts the 404s that route-model binding answers for
 * ids that do not exist, before any authentication runs.
 */
class ThrottleUnauthenticatedSdkRequests
{
    use InteractsWithTime;

    public const LIMITER = 'sdk-unauthenticated';

    public function __construct(protected RateLimiter $limiter) {}

    public function handle(Request $request, Closure $next): Response
    {
        $limit = $this->limit($request);
        $key = md5(self::LIMITER.$limit->key);

        $exhausted = $this->limiter->tooManyAttempts($key, $limit->maxAttempts);

        $response = $next($request);

        if ($request->attributes->get('principal') instanceof PrincipalDTO) {
            return $response;
        }

        if ($exhausted) {
            $retryAfter = $this->limiter->availableIn($key);

            throw new ThrottleRequestsException('Too Many Attempts.', null, [
                'X-RateLimit-Limit' => $limit->maxAttempts,
                'X-RateLimit-Remaining' => 0,
                'Retry-After' => $retryAfter,
                'X-RateLimit-Reset' => $this->availableAt($retryAfter),
            ]);
        }

        $this->limiter->hit($key, $limit->decaySeconds);

        $response->headers->add([
            'X-RateLimit-Limit' => $limit->maxAttempts,
            'X-RateLimit-Remaining' => $this->limiter->retriesLeft($key, $limit->maxAttempts),
        ]);

        return $response;
    }

    protected function limit(Request $request): Limit
    {
        $limiter = $this->limiter->limiter(self::LIMITER);
        $limit = $limiter ? $limiter($request) : null;

        if (! $limit instanceof Limit) {
            throw new RuntimeException('The '.self::LIMITER.' rate limiter must return a single Limit.');
        }

        return $limit;
    }
}
