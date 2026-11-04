<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Proxy addresses or CIDR ranges whose X-Forwarded-* headers may be trusted,
    | as a comma-separated string, or '*' when the application is only reachable
    | through a proxy you control.
    |
    | This is read here rather than in bootstrap/app.php on purpose. The
    | withMiddleware() closure runs when the HTTP kernel is resolved, which is
    | BEFORE the framework loads .env, so an env() call there sees nothing for
    | any .env-based deployment and silently trusts no proxy. Illuminate's
    | TrustProxies middleware reads this config value per request instead, which
    | is after the environment and config are loaded, and it survives
    | `config:cache`.
    |
    | Every IP-keyed rate limit depends on this being right. Behind a load
    | balancer with it unset, $request->ip() is the balancer and the whole
    | platform shares one auth bucket. Set to the exposed origin's proxy CIDRs
    | on a directly reachable origin, trusting a forwarded header from an
    | untrusted peer lets any caller forge its own address and bypass every
    | IP-keyed limit.
    |
    */

    'proxies' => env('TRUSTED_PROXIES'),

];
