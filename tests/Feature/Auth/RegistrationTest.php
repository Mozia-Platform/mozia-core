<?php

// REL-05: Dashboard registration is opt-in (MOZIA_REGISTRATION_ENABLED, off by default).
// These tests exercise the feature itself, so they turn it on; SecureInstallTest covers
// the default, closed state.
beforeEach(function () {
    config(['mozia.registration.enabled' => true]);
});

test('registration screen can be rendered', function () {
    $response = $this->get(route('register'));

    $response->assertOk();
});

test('new users can register', function () {
    $response = $this->post(route('register.store'), [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('registration is closed unless the deployment enables it', function () {
    config(['mozia.registration.enabled' => false]);

    $this->get('/register')->assertNotFound();
    $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertNotFound();

    $this->assertGuest();
});
