<?php

uses(Tests\TestCase::class);

use App\Services\LifecycleHooks\HookDepthToken;

beforeEach(fn () => config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32))));

it('issues a token that verifies back to the same depth', function (): void {
    expect(HookDepthToken::verify(HookDepthToken::issue(0)))->toBe(0);
    expect(HookDepthToken::verify(HookDepthToken::issue(2)))->toBe(2);
});

it('rejects a plaintext integer (client cannot forge depth)', function (): void {
    expect(HookDepthToken::verify('5'))->toBeNull();
    expect(HookDepthToken::verify('5.9999999999.deadbeef'))->toBeNull();
});

it('rejects a tampered depth with a valid-looking structure', function (): void {
    $token = HookDepthToken::issue(1);
    [$d, $exp, $mac] = explode('.', $token);
    // bump the depth but keep the old MAC → must fail
    expect(HookDepthToken::verify('9.'.$exp.'.'.$mac))->toBeNull();
});

it('rejects an expired token', function (): void {
    $past = time() - 10_000;
    $token = HookDepthToken::issue(1, $past); // expiry = past + TTL, already elapsed
    expect(HookDepthToken::verify($token))->toBeNull();
});

it('rejects null/empty/garbage', function (): void {
    expect(HookDepthToken::verify(null))->toBeNull();
    expect(HookDepthToken::verify(''))->toBeNull();
    expect(HookDepthToken::verify('garbage'))->toBeNull();
});

it('a token signed under a different app key does not verify', function (): void {
    $token = HookDepthToken::issue(1);
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('x', 32)));
    expect(HookDepthToken::verify($token))->toBeNull();
});
