<?php

namespace App\Http\Middleware;

use App\Support\PrincipalDTO;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\InteractsWithTime;
use Laravel\Sanctum\Sanctum;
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
 * Once a client address is over budget:
 *  - a request carrying NO credential (see carriesCredential()) is refused with 429
 *    RATE_LIMIT before anything downstream runs -- no route-model binding, no app or key
 *    lookup -- because it cannot authenticate anyway;
 *  - a request carrying a credential still goes through authentication. If it
 *    authenticates it proceeds normally, so an attacker sharing an address (or IPv6 /64)
 *    with a signed-in user cannot lock that user out by failing authentication; if it
 *    does not, it gets 429 instead of 401/403/404.
 *
 * bootstrap/app.php puts this class first in the SDK middleware order, ahead of
 * authentication and of route-model binding (which runs after authentication), so an
 * over-budget request with no credential costs no database lookup at all.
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

        if ($exhausted && ! $this->carriesCredential($request)) {
            throw $this->tooManyAttempts($key, $limit);
        }

        $response = $next($request);

        if ($request->attributes->get('principal') instanceof PrincipalDTO) {
            return $response;
        }

        if ($exhausted) {
            throw $this->tooManyAttempts($key, $limit);
        }

        $this->limiter->hit($key, $limit->decaySeconds);

        $response->headers->add([
            'X-RateLimit-Limit' => $limit->maxAttempts,
            'X-RateLimit-Remaining' => $this->limiter->retriesLeft($key, $limit->maxAttempts),
        ]);

        return $response;
    }

    /**
     * Whether the request carries anything the SDK auth middleware could authenticate.
     *
     * AuthenticateAppUser reads X-Mozia-Session-Token, then X-Mozia-App-Key or
     * X-Mozia-Api-Key, then the Sanctum guard; AuthenticateWithMoziaKey reads
     * X-Mozia-Api-Key, then the Sanctum guard. The Sanctum guard authenticates from the
     * `web` guard (the session cookie, or a remember-me cookie) or from the bearer token
     * in the Authorization header. So any of those headers, or ANY cookie, counts as a
     * credential; a custom Sanctum token-retrieval callback could read anything, so with
     * one registered every request counts. This only decides whether an over-budget
     * request may still try to authenticate -- it never lets a request skip the budget.
     */
    protected function carriesCredential(Request $request): bool
    {
        foreach (['X-Mozia-Session-Token', 'X-Mozia-App-Key', 'X-Mozia-Api-Key', 'Authorization'] as $header) {
            if ($request->headers->has($header)) {
                return true;
            }
        }

        return $request->cookies->count() > 0
            || is_callable(Sanctum::$accessTokenRetrievalCallback);
    }

    protected function tooManyAttempts(string $key, Limit $limit): ThrottleRequestsException
    {
        $retryAfter = $this->limiter->availableIn($key);

        return new ThrottleRequestsException('Too Many Attempts.', null, [
            'X-RateLimit-Limit' => $limit->maxAttempts,
            'X-RateLimit-Remaining' => 0,
            'Retry-After' => $retryAfter,
            'X-RateLimit-Reset' => $this->availableAt($retryAfter),
        ]);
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
