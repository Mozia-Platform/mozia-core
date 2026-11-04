<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

uses(TestCase::class);

/**
 * AUTH-01. The duplicate-registration bug these limiters came from was silent: two
 * providers registered the same names, the second overwrote the first, and no
 * integration test could tell the difference because the surviving limiter still
 * returned 429 eventually. Only the shape of what is registered reveals it.
 *
 * These assertions run in milliseconds and touch no database. If anyone re-adds an
 * app-* limiter to AppServiceProvider, or drops a backstop, this fails immediately.
 */
function limitsFor(string $name, string $email = 'spray@example.com', string $segment = '7'): array
{
    $request = Request::create("http://localhost/api/apps/{$segment}/auth/login", 'POST', ['email' => $email]);
    $request->setRouteResolver(fn () => new class($segment)
    {
        public function __construct(private string $segment) {}

        public function parameter(string $key): ?string
        {
            return $key === 'app' ? $this->segment : null;
        }
    });

    $limits = RateLimiter::limiter($name)($request);

    return is_array($limits) ? $limits : [$limits];
}

test('each app auth limiter registers both a narrow key and an IP backstop', function (string $name, int $backstop, int $narrow): void {
    $limits = limitsFor($name);

    expect($limits)->toHaveCount(2)
        ->and($limits[0]->maxAttempts)->toBe($backstop)
        ->and($limits[1]->maxAttempts)->toBe($narrow);
})->with([
    ['app-login', 15, 10],
    ['app-signup', 10, 5],
    ['app-forgot-password', 5, 3],
]);

test('the backstop key depends on neither the email nor the app', function (string $name): void {
    $a = limitsFor($name, 'one@example.com', '7')[0]->key;
    $b = limitsFor($name, 'two@example.com', '9')[0]->key;

    expect($a)->toBe($b);
})->with(['app-login', 'app-signup', 'app-forgot-password']);

test('the narrow login key does vary by email, which is why the backstop exists', function (): void {
    expect(limitsFor('app-login', 'one@example.com')[1]->key)
        ->not->toBe(limitsFor('app-login', 'two@example.com')[1]->key);
});

test('a padded app segment produces the same narrow key', function (): void {
    expect(limitsFor('app-login', 'same@example.com', '7')[1]->key)
        ->toBe(limitsFor('app-login', 'same@example.com', '007')[1]->key);
});

test('only the login backstop defers counting to failed responses', function (): void {
    expect(limitsFor('app-login')[0]->afterCallback)->not->toBeNull()
        ->and(limitsFor('app-login')[1]->afterCallback)->toBeNull()
        ->and(limitsFor('app-signup')[0]->afterCallback)->toBeNull()
        ->and(limitsFor('app-forgot-password')[0]->afterCallback)->toBeNull();
});

test('the login backstop counts failures and ignores successes', function (): void {
    $after = limitsFor('app-login')[0]->afterCallback;

    expect($after(new Illuminate\Http\Response('', 200)))->toBeFalse()
        ->and($after(new Illuminate\Http\Response('', 401)))->toBeTrue()
        ->and($after(new Illuminate\Http\Response('', 422)))->toBeTrue();
});

test('app-reset-password remains a single IP-keyed limit', function (): void {
    $limits = limitsFor('app-reset-password');

    expect($limits)->toHaveCount(1)
        ->and($limits[0]->maxAttempts)->toBe(5)
        ->and($limits[0]->key)->toContain('|reset');
});

test('no X-Forwarded-For is honoured while no proxy is trusted', function (): void {
    expect(config('trustedproxy.proxies'))->toBeEmpty();

    $request = Request::create('http://localhost/api/apps/7/auth/login', 'POST', ['email' => 'a@example.com']);
    $request->headers->set('X-Forwarded-For', '203.0.113.9');
    $request->setRouteResolver(fn () => new class
    {
        public function parameter(string $key): ?string
        {
            return $key === 'app' ? '7' : null;
        }
    });

    $limit = RateLimiter::limiter('app-login')($request)[0];

    expect($limit->key)->not->toContain('203.0.113.9');
});
