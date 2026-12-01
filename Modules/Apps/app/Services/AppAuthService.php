<?php

namespace Modules\Apps\app\Services;

use App\Events\AppUserLoggedIn;
use App\Events\AppUserRegistered;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Modules\Apps\app\Exceptions\InstallationOwnershipConflictException;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Apps\app\Models\Installation;

class AppAuthService
{
    public function __construct(
        protected AppSessionService $sessionService,
        protected InstallationService $installationService,
        protected AppPasswordResetService $passwordResetService,
    ) {}

    /**
     * Sign up a new app-level user for a specific app.
     *
     * @param  array{name: string, email: string, password: string, device_info?: array<string, mixed>}  $data
     * @return array{user: AppUser, session: AppSession, session_token: string, installation: Installation|null}
     */
    public function signup(App $app, array $data): array
    {
        $existing = AppUser::query()
            ->where('app_id', $app->id)
            ->where('email', $data['email'])
            ->first();

        if ($existing) {
            // withMessages, not a hand-built response: the exception handler rebuilds
            // the body from $exception->errors(), so a custom `response:` paired with an
            // empty validator was discarded and the caller got `"errors": []` -- a 422
            // with no reason in it.
            throw \Illuminate\Validation\ValidationException::withMessages([
                'email' => ['This email is already registered for this app.'],
            ]);
        }

        $appUser = AppUser::query()->create([
            'app_id' => $app->id,
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
        ]);

        event(new AppUserRegistered($app, $appUser));

        return $this->createAuthSession($app, $appUser, $data['device_info'] ?? null);
    }

    /**
     * Log in an app-level user for a specific app.
     *
     * @param  array{email: string, password: string, device_info?: array<string, mixed>}  $data
     * @return array{user: AppUser, session: AppSession, session_token: string, installation: Installation|null}
     */
    public function login(App $app, array $data): array
    {
        $appUser = AppUser::query()
            ->where('app_id', $app->id)
            ->where('email', $data['email'])
            ->first();

        // An unknown address is checked against a stand-in hash, so it costs the same
        // password hash as a known one: a fast answer no longer says "not registered".
        $passwordMatches = Hash::check($data['password'], $appUser?->password ?? self::unknownUserHash());

        if (! $appUser || ! $passwordMatches) {
            // Same as signup: the reason has to survive into $exception->errors() or
            // the caller sees a bare 422. The message stays deliberately generic so it
            // does not reveal whether the address is registered.
            throw \Illuminate\Validation\ValidationException::withMessages([
                'email' => ['The provided credentials are incorrect.'],
            ]);
        }

        event(new AppUserLoggedIn($app, $appUser));

        return $this->createAuthSession($app, $appUser, $data['device_info'] ?? null);
    }

    /**
     * A hash of a random secret, made once per process with the configured hasher, that
     * no password matches. Login checks it for an address with no account.
     */
    protected static function unknownUserHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(Str::random(40));
    }

    /**
     * Log out an app-level user by revoking their session token.
     */
    public function logout(App $app, string $sessionToken, bool $deleteInstallation = false): bool
    {
        $session = $this->sessionService->validateToken($sessionToken);

        if (! $session || $session->app_id !== $app->id) {
            return false;
        }

        if ($deleteInstallation && $session->device_info) {
            $deviceName = $session->device_info['device_name'] ?? null;
            if ($deviceName) {
                Installation::query()
                    ->where('app_id', $app->id)
                    ->where('app_user_id', $session->app_user_id)
                    ->where('device_token', $deviceName)
                    ->delete();
            }
        }

        return $this->sessionService->revoke($session);
    }

    /**
     * Log out the current user from an app.
     */
    public function logoutCurrentUser(App $app, ?string $sessionToken = null, bool $deleteInstallation = false): bool
    {
        if ($sessionToken) {
            return $this->logout($app, $sessionToken, $deleteInstallation);
        }

        return false;
    }

    /**
     * Initiate a forgot-password flow for an app-level user.
     *
     * @return array{success: bool, message: string, raw_token?: string}
     */
    public function forgotPassword(App $app, string $email): array
    {
        $result = $this->passwordResetService->createToken($app, $email);

        // Intentionally returns success even when user not found to prevent enumeration.
        // In production, the raw_token would be emailed to the user rather than returned.
        return [
            'success' => true,
            'message' => 'If an account with that email exists, a password reset link has been sent.',
        ];
    }

    /**
     * Reset an app-level user's password. Requires a valid token.
     */
    public function resetPassword(App $app, string $email, string $newPassword, string $token): bool
    {
        $success = $this->passwordResetService->resetPassword($app, $email, $token, $newPassword);

        if ($success) {
            $appUser = AppUser::query()
                ->where('app_id', $app->id)
                ->where('email', $email)
                ->first();

            if ($appUser) {
                $this->sessionService->revokeAllForAppUser($app, $appUser);
            }
        }

        return $success;
    }

    /**
     * Social login (Google). Find or create app user from OAuth provider.
     *
     * @param  array{provider: string, access_token?: string, id_token?: string}  $data
     */
    public function socialLogin(App $app, array $data): ?AppUser
    {
        $provider = $data['provider'] ?? 'google';

        if ($provider !== 'google') {
            return null;
        }

        try {
            $driver = Socialite::driver('google')->stateless();
            $token = $data['id_token'] ?? $data['access_token'] ?? null;

            if (! $token) {
                return null;
            }

            $socialUser = $driver->userFromToken($token);
        } catch (\Throwable) {
            return null;
        }

        $email = $socialUser->getEmail();
        if (! $email) {
            return null;
        }

        $appUser = AppUser::query()
            ->where('app_id', $app->id)
            ->where('email', $email)
            ->first();

        if (! $appUser) {
            $appUser = AppUser::query()->create([
                'app_id' => $app->id,
                'name' => $socialUser->getName() ?? explode('@', $email)[0],
                'email' => $email,
                'password' => Hash::make(Str::random(32)),
                'email_verified_at' => now(),
            ]);
            event(new AppUserRegistered($app, $appUser));
        } else {
            event(new AppUserLoggedIn($app, $appUser));
        }

        return $appUser;
    }

    /**
     * Create a session and optional installation for an app user.
     *
     * @param  array<string, mixed>|null  $deviceInfo
     * @return array{user: AppUser, session: AppSession, session_token: string, installation: Installation|null}
     */
    public function createAuthSession(App $app, AppUser $appUser, ?array $deviceInfo = null): array
    {
        $rawToken = $this->generateRawToken();

        $session = $this->sessionService->create($app, $appUser, [
            'device_info' => $deviceInfo,
            'ip_address' => request()->ip(),
        ], $rawToken);

        $installation = null;
        if ($deviceInfo) {
            // Push-03 `register` (not the removed `upsert`): the owner is the AUTHENTICATED app user,
            // passed explicitly, never read from the body — and the installation is linked to THIS
            // session so a per-device logout and the app-user self-management routes can find it.
            //
            // Device conflicts must not break authentication or steal a device. If this device's
            // token still belongs to a DIFFERENT user who has not logged out, registration throws:
            // the login/signup itself succeeds and a session is issued, but no installation is bound
            // (installation stays null) — the device simply won't receive this user's notifications
            // until the prior owner logs out. Authentication is never left partially committed.
            try {
                $installation = $this->installationService->register($app, [
                    'device_token' => $deviceInfo['device_name'] ?? ('appuser:'.$appUser->id.':'.Str::random(16)),
                    'device_type' => $this->detectDeviceType($deviceInfo),
                    'app_version' => $deviceInfo['app_version'] ?? null,
                    'locale' => $deviceInfo['locale'] ?? null,
                    'push_type' => $deviceInfo['push_type'] ?? null,
                ], $appUser->id, $session->id);
            } catch (InstallationOwnershipConflictException) {
                $installation = null;
            }
        }

        return [
            'user' => $appUser,
            'session' => $session,
            'session_token' => $rawToken,
            'installation' => $installation,
        ];
    }

    /**
     * Generate a cryptographically secure raw session token.
     */
    protected function generateRawToken(): string
    {
        return 'mz_session_'.bin2hex(random_bytes(32));
    }

    protected function detectDeviceType(?array $deviceInfo): string
    {
        if (! $deviceInfo) {
            return 'unknown';
        }

        $os = strtolower($deviceInfo['os'] ?? '');
        $browser = strtolower($deviceInfo['browser'] ?? '');
        $deviceName = strtolower($deviceInfo['device_name'] ?? '');

        if (str_contains($os, 'ios') || str_contains($deviceName, 'iphone') || str_contains($deviceName, 'ipad')) {
            return 'ios';
        }

        if (str_contains($os, 'android') || str_contains($deviceName, 'android')) {
            return 'android';
        }

        if (str_contains($browser, 'chrome') || str_contains($browser, 'firefox') || str_contains($browser, 'safari')) {
            return 'web';
        }

        return 'other';
    }
}
