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
