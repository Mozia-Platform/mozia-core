<?php

use App\Enums\AppKeyType;
use App\Exceptions\CloudCode\CloudCodeDisabledException;
use App\Http\Middleware\AuthenticateAppUser;
use App\Http\Middleware\AuthenticateWithMoziaKey;
use App\Http\Middleware\ResolveAppContext;
use App\Models\CloudFunction;
use App\Services\CloudCode\CloudFunctionRunner;
use App\Support\Security\AppKeyCapabilityRegistry;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Modules\Apps\app\Models\AppKey;
use Modules\CloudCode\app\Jobs\ProcessCloudCodeJob;
use Modules\CloudCode\app\Services\CloudCodeService;
use Tests\TestCase;

uses(TestCase::class);

it('refuses direct in-process execution with the stable disabled code', function (): void {
    $function = new CloudFunction([
        'app_id' => 100,
        'name' => 'stored-only',
        'code' => 'return "must-not-execute";',
        'active' => true,
    ]);

    $result = app(CloudFunctionRunner::class)->execute($function, ['safe' => true]);

    expect($result)->toBe([
        'success' => false,
        'error' => 'Cloud Code execution is disabled until an isolated runtime is available.',
        'code' => 'CLOUD_CODE_DISABLED',
    ]);
});

it('does not enqueue new cloud code execution jobs', function (): void {
    Queue::fake();

    expect(fn () => app(CloudCodeService::class)->runFunction(100, 'stored-only'))
        ->toThrow(CloudCodeDisabledException::class, 'Cloud Code execution is disabled');

    Queue::assertNotPushed(ProcessCloudCodeJob::class);
});

it('makes already queued cloud code jobs inert', function (): void {
    $job = new ProcessCloudCodeJob(100, 'stored-only', ['safe' => true]);

    expect(fn () => $job->handle())
        ->toThrow(CloudCodeDisabledException::class, 'Cloud Code execution is disabled');
});

it('inventories every route and method protected by key-capable middleware', function (): void {
    $registry = app(AppKeyCapabilityRegistry::class);
    $keyMiddleware = [
        AuthenticateAppUser::class,
        AuthenticateWithMoziaKey::class,
        ResolveAppContext::class,
    ];

    $unmapped = collect(Route::getRoutes()->getRoutes())
        ->filter(function (LaravelRoute $route) use ($keyMiddleware): bool {
            return collect($route->gatherMiddleware())->intersect($keyMiddleware)->isNotEmpty();
        })
        ->flatMap(function (LaravelRoute $route) use ($registry): array {
            return collect($route->methods())
                ->reject(fn (string $method): bool => in_array($method, ['HEAD', 'OPTIONS'], true))
                ->filter(fn (string $method): bool => $registry->requiredCapability($route->getName(), $method) === null)
                ->map(fn (string $method): string => "{$method} {$route->uri()} ({$route->getName()})")
                ->all();
        })
        ->values()
        ->all();

    expect($unmapped)->toBe([]);
});

it('grants no key type cloud code management or invocation capability', function (): void {
    $registry = app(AppKeyCapabilityRegistry::class);

    foreach (AppKeyType::cases() as $type) {
        expect($registry->capabilitiesFor($type))
            ->not->toContain('cloud-code.manage')
            ->not->toContain('cloud-code.invoke');
    }
});

it('classifies application ids as identifiers rather than credentials', function (): void {
    expect(app(AppKeyCapabilityRegistry::class)->isCredentialType(AppKeyType::ApplicationId))->toBeFalse();
});

it('does not let null or empty scopes broaden a key type capability profile', function (): void {
    $registry = app(AppKeyCapabilityRegistry::class);

    foreach ([null, []] as $scopes) {
        $key = new AppKey([
            'key_type' => AppKeyType::JavascriptKey,
            'scopes' => $scopes,
        ]);

        expect($registry->allows($key, 'api.records.index', 'GET'))->toBeTrue()
            ->and($registry->allows($key, 'api.records.store', 'POST'))->toBeFalse()
            ->and($registry->allows($key, 'api.functions.store', 'POST'))->toBeFalse();
    }
});

it('keeps master keys in the secret server-side key classification', function (): void {
    expect(AppKeyType::MasterKey->isSecret())->toBeTrue()
        ->and(AppKeyType::publicTypes())->not->toContain(AppKeyType::MasterKey)
        ->and(AppKeyType::secretTypes())->toContain(AppKeyType::MasterKey);
});
