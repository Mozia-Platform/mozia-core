<?php

use App\Exceptions\CloudCode\CloudCodeDisabledException;
use App\Exceptions\Push\PushUnavailableException;
use App\Exceptions\RelationDeleteRestrictedException;
use App\Http\Middleware\AddRequestId;
use App\Http\Middleware\AuthenticateAppUser;
use App\Http\Middleware\AuthenticateWithMoziaKey;
use App\Http\Middleware\EnforceQuota;
use App\Http\Middleware\EnsureDevtoolsEnabled;
use App\Http\Middleware\EnsureResourceBelongsToApp;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LimitRequestSize;
use App\Http\Middleware\LogApiRequest;
use App\Http\Middleware\ResolveAppContext;
use App\Http\Middleware\ThrottleSdkRequests;
use App\Http\Middleware\ThrottleUnauthenticatedSdkRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    // Listeners are registered explicitly in AppServiceProvider::configureEvents().
    // Discovery registered everything in app/Listeners a second time, so each record
    // write stored two version rows (REL-14 G11).
    ->withEvents(discover: false)
    ->withMiddleware(function (Middleware $middleware): void {
        // Trusted proxies are configured in config/trustedproxy.php, NOT here: this
        // closure runs when the HTTP kernel is resolved, before .env is loaded, so an
        // env() call at this point reads nothing and silently trusts no proxy.
        //
        // Only the header set is fixed here, because it is a constant. X-Forwarded-Host
        // is deliberately excluded: trusting it would let a caller control the host used
        // for URL generation, and nothing in Mozia needs a proxy-supplied host.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO);

        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->api(prepend: [
            EnsureFrontendRequestsAreStateful::class,
            AddRequestId::class,
        ]);

        $middleware->statefulApi();

        $middleware->alias([
            'mozia.api-key' => AuthenticateWithMoziaKey::class,
            'mozia.app-auth' => AuthenticateAppUser::class,
            'mozia.context' => ResolveAppContext::class,
            'mozia.quota' => EnforceQuota::class,
            'mozia.scope' => EnsureResourceBelongsToApp::class,
            'mozia.devtools' => EnsureDevtoolsEnabled::class,
            'mozia.limit-size' => LimitRequestSize::class,
            'mozia.log-request' => LogApiRequest::class,
            'mozia.throttle-unauthenticated' => ThrottleUnauthenticatedSdkRequests::class,
            'mozia.throttle-sdk' => ThrottleSdkRequests::class,
        ]);

        // F5: on SDK routes the order is unauthenticated budget -> authentication ->
        // principal budget -> route-model binding. Each entry is inserted directly before
        // SubstituteBindings, so they keep the order written here, and the router sorts any
        // route that uses them into it whatever the route file declares.
        //
        // Authentication goes before binding so that a missing id is not a second oracle:
        // a caller without valid credentials gets 401 whether or not the record exists,
        // and a signed-in caller's 404 for a missing id is counted in the same principal
        // bucket, with the same X-RateLimit-* headers, as the 404 for a record it may not
        // read. Both auth middleware resolve {app} themselves and never read a bound model.
        //
        // ThrottleSdkRequests is listed here under its own name. It must not extend
        // ThrottleRequests: that class already sits higher in the list (ahead of
        // AuthenticatesSessions), which is what used to hoist `throttle:sdk` before auth.
        foreach ([
            ThrottleUnauthenticatedSdkRequests::class,
            AuthenticateAppUser::class,
            AuthenticateWithMoziaKey::class,
            ThrottleSdkRequests::class,
        ] as $sdkMiddleware) {
            $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: $sdkMiddleware);
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash([
            'config',
            'password',
            'password_confirmation',
            'current_password',
        ]);

        if (class_exists(\Sentry\Laravel\Integration::class)) {
            \Sentry\Laravel\Integration::handles($exceptions);
        }

        $exceptions->render(function (\Illuminate\Auth\AuthenticationException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated.',
                    'code' => 'UNAUTHENTICATED',
                ], 401);
            }
        });

        // REL-06: an unavailable feature answers with its documented code on every API
        // request, not only on one that sent `Accept: application/json` -- otherwise a plain
        // curl got the framework's 500 for the same refusal.
        $exceptions->render(function (CloudCodeDisabledException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => CloudCodeDisabledException::MESSAGE,
                    'code' => CloudCodeDisabledException::ERROR_CODE,
                ], 503);
            }
        });

        // REL-09B: a body over PHP's post_max_size. The supported upload is 50 MB
        // (UploadFileRequest); post_max_size sits above it to leave room for multipart
        // framing, so this only answers bodies no supported request sends. Same JSON shape
        // and code as the image's nginx answers above client_max_body_size.
        $exceptions->render(function (\Illuminate\Http\Exceptions\PostTooLargeException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Request body too large. Maximum upload: 50 MB.',
                    'code' => 'PAYLOAD_TOO_LARGE',
                ], 413);
            }
        });

        $exceptions->render(function (PushUnavailableException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => PushUnavailableException::MESSAGE,
                    'code' => PushUnavailableException::ERROR_CODE,
                ], 501);
            }
        });

        $exceptions->render(function (\App\Exceptions\Push\IdempotencyConflictException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => \App\Exceptions\Push\IdempotencyConflictException::MESSAGE,
                    'code' => \App\Exceptions\Push\IdempotencyConflictException::ERROR_CODE,
                ], 409);
            }
        });

        // Lifecycle Hooks (Core 1.5.0): a before-hook rejected/was unavailable (422), a concurrent
        // change made the hook's view stale (409), or the recursion limit was reached (422). The
        // hook-supplied reason is surfaced (short, non-sensitive) when present.
        $exceptions->render(function (\App\Exceptions\LifecycleHooks\LifecycleHookException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(array_filter([
                    'success' => false,
                    'message' => $e->getMessage(),
                    'code' => $e::ERROR_CODE,
                    'reason' => $e->reason,
                ], static fn ($v) => $v !== null), $e::STATUS);
            }
        });

        // A2 (1.1.2): a delete refused by a relation on_delete rule stored before 1.1.2, which
        // is enforced as restrict. The message is generic: no collection, field or referencing
        // record. An expected refusal, not an error to report.
        $exceptions->dontReport(RelationDeleteRestrictedException::class);
        $exceptions->render(function (RelationDeleteRestrictedException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                    'code' => RelationDeleteRestrictedException::ERROR_CODE,
                ], RelationDeleteRestrictedException::STATUS);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage() ?: 'You do not have permission to perform this action.',
                    'code' => 'FORBIDDEN',
                ], 403);
            }
        });

        $exceptions->render(function (\Illuminate\Validation\ValidationException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed.',
                    'code' => 'VALIDATION_ERROR',
                    'errors' => $e->errors(),
                ], 422);
            }
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Resource not found.',
                    'code' => 'NOT_FOUND',
                ], 404);
            }
        });

        // The throttle middleware puts Retry-After and X-RateLimit-* on the exception. A
        // fresh JSON response would drop them, and a client could not tell when to retry.
        // F5: answered on every API request, like the REL-06 codes above, so a plain curl
        // that is refused for its address also gets RATE_LIMIT rather than an HTML page.
        $exceptions->render(function (\Illuminate\Http\Exceptions\ThrottleRequestsException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Rate limit exceeded',
                    'code' => 'RATE_LIMIT',
                ], 429, $e->getHeaders());
            }
        });
    })->create();
