<?php

use App\Models\User;

test('cli token returns sanctum token for valid credentials', function () {
    User::factory()->create([
        'email' => 'cli@example.com',
        'password' => 'secret123',
    ]);

    $response = $this->postJson('/api/cli/token', [
        'email' => 'cli@example.com',
        'password' => 'secret123',
    ]);

    $response->assertOk()
        ->assertJsonStructure([
            'success',
            'data' => [
                'token',
                'user' => ['id', 'name', 'email'],
            ],
        ])
        ->assertJson([
            'success' => true,
            'data' => [
                'user' => [
                    'email' => 'cli@example.com',
                ],
            ],
        ]);

    expect($response->json('data.token'))->toBeString()->not->toBeEmpty();
});

test('cli token rejects invalid credentials', function () {
    User::factory()->create([
        'email' => 'cli@example.com',
    ]);

    $response = $this->postJson('/api/cli/token', [
        'email' => 'cli@example.com',
        'password' => 'wrong-password',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);
});

test('cli token rejects missing email', function () {
    $response = $this->postJson('/api/cli/token', [
        'password' => 'secret',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['email']);
});

test('cli token rejects missing password', function () {
    $response = $this->postJson('/api/cli/token', [
        'email' => 'user@example.com',
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['password']);
});

test('cli token can revoke itself', function () {
    $user = User::factory()->create(['email' => 'cli@example.com', 'password' => 'secret123']);
    $token = $this->postJson('/api/cli/token', ['email' => 'cli@example.com', 'password' => 'secret123'])
        ->assertOk()
        ->json('data.token');

    // The login above also signed the user into the web guard of this test's session.
    // A CLI request carries no session cookie, so drop it: only the bearer token counts.
    $this->flushSession();
    $this->app['auth']->forgetGuards();

    $this->withToken($token)->getJson('/api/apps')->assertOk();

    $this->app['auth']->forgetGuards();

    $this->withToken($token)->deleteJson('/api/cli/token')
        ->assertOk()
        ->assertExactJson(['success' => true, 'message' => 'CLI token revoked.']);

    expect($user->tokens()->count())->toBe(0);

    $this->app['auth']->forgetGuards();

    $this->withToken($token)->getJson('/api/apps')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');
});

test('cli token revoke deletes only the presented token', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $presented = $user->createToken('mozia-cli')->plainTextToken;
    $user->createToken('mozia-cli');
    $other->createToken('mozia-cli');

    $this->withToken($presented)->deleteJson('/api/cli/token')->assertOk();

    expect($user->tokens()->count())->toBe(1)
        ->and($other->tokens()->count())->toBe(1);
});

test('cli token revoke requires authentication', function () {
    $this->deleteJson('/api/cli/token')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');
});

test('cli token revoke refuses a request without a cli token', function () {
    $user = User::factory()->create();
    $user->createToken('mozia-cli');
    $otherToken = $user->createToken('some-integration')->plainTextToken;

    $this->withToken($otherToken)->deleteJson('/api/cli/token')
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');

    $this->app['auth']->forgetGuards();

    $this->actingAs($user)->deleteJson('/api/cli/token')
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');

    expect($user->tokens()->count())->toBe(2);
});
