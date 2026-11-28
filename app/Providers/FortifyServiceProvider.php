<?php

namespace App\Providers;

use App\Actions\Fortify\ConfirmTwoFactorAuthentication;
use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Http\Controllers\Api\CliAuthController;
use App\Http\Controllers\Auth\TwoFactorAuthenticatedSessionController;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication as FortifyConfirmTwoFactorAuthentication;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController as FortifyTwoFactorAuthenticatedSessionController;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Fortify route names throttled by throttlePasswordRoutes().
     *
     * @var array<int, string>
     */
    public const THROTTLED_PASSWORD_ROUTES = ['password.email', 'password.update', 'password.confirm.store'];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Fortify resolves its controllers and actions through the container, so binding
        // a subclass is enough; Fortify's routes, names and middleware stay as they are.
        //
        // The Dashboard 2FA challenge spends recovery codes under the user's row lock,
        // through the same RecoveryCodes service as CLI login.
        $this->app->bind(FortifyTwoFactorAuthenticatedSessionController::class, TwoFactorAuthenticatedSessionController::class);

        // Confirming 2FA deletes the account's password-only CLI tokens, atomically and
        // under the same row lock CLI login takes.
        $this->app->bind(FortifyConfirmTwoFactorAuthentication::class, ConfirmTwoFactorAuthentication::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();
        $this->throttlePasswordRoutes();
    }

    /**
     * The dashboard password routes Fortify registers without any throttle (A11).
     *
     * POST /forgot-password and POST /reset-password are open to guests. The first tells
     * an unknown address from a registered one and mails a reset link; the second checks a
     * reset token, with bcrypt, for any registered address it is given. POST
     * /user/confirm-password checks the signed-in user's password, the same check PUT
     * settings/password makes under throttle:6,1. Fortify has no limiter setting for these
     * routes (only login, two-factor and verification), so the limit is attached to its
     * routes by name, with the settings/password value. The third throttle argument gives
     * each route its own bucket: per address for a guest, per user once signed in.
     *
     * After boot, so the routes exist whatever order the providers boot in. With cached
     * routes there is nothing to change here: the cache was built with the middleware.
     */
    private function throttlePasswordRoutes(): void
    {
        $this->app->booted(function (): void {
            foreach (Route::getRoutes()->getRoutes() as $route) {
                $name = $route->getName();

                if (in_array($name, self::THROTTLED_PASSWORD_ROUTES, true)) {
                    $route->middleware("throttle:6,1,{$name}");
                }
            }
        });
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'canRegister' => (bool) config('mozia.registration.enabled'),
            'status' => $request->session()->get('status'),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(fn () => Inertia::render('auth/register'));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        // Dashboard registration, when a deployment enables it (REL-05): per address.
        RateLimiter::for('register', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('mozia.registration.per_minute', 5)))->by($request->ip());
        });

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        // mozia-cli login (POST /api/cli/token): the 5/min per address it always had, plus
        // 5 WRONG second factors per minute per account, whatever the address -- the CLI
        // counterpart of the 'two-factor' limiter above. Only a caller that already has the
        // password reaches the second factor, so only that caller can use up the account's
        // budget; a wrong password is counted by the address limit alone. The address
        // limit is listed last so its headers are the ones a normal response carries.
        RateLimiter::for('cli-token', function (Request $request) {
            $account = Str::transliterate(Str::lower((string) $request->input('email')));

            return [
                Limit::perMinute(5)
                    ->by('second-factor|'.$account)
                    ->after(fn () => $request->attributes->get(CliAuthController::SECOND_FACTOR_FAILED) === true),
                Limit::perMinute(5)->by($this->ipBucket($request)),
            ];
        });

        // The app-* limiters below each return TWO limits, and Laravel enforces both.
        //
        // The narrow one is keyed per account or per app and catches someone hammering a
        // single target. On its own it is trivially sidestepped: app-login is keyed by
        // email, so spraying a different username each request gets a fresh bucket every
        // time, and the per-app keys multiply by the number of apps an attacker touches.
        //
        // The second is an IP backstop that ignores email and app entirely, so one source
        // is bounded however it varies its input. These values were previously registered
        // in AppServiceProvider and were dead — both providers registered the same names
        // and Fortify, booting second, silently overwrote them.
        //
        // Both keys depend on $request->ip() being the client. See config/trustedproxy.php:
        // behind a proxy that is not trusted there, every caller shares one bucket.

        // Per-app login: 10/min per email+IP+app, plus 15 FAILURES/min per IP.
        //
        // The backstop counts only failed attempts. A spraying attacker produces nothing
        // but failures and is bounded at 15/min regardless of how many usernames it
        // tries; an office or mobile carrier NAT, where hundreds of people legitimately
        // share one address, is never throttled for logging in successfully.
        RateLimiter::for('app-login', function (Request $request) {
            $throttleKey = Str::transliterate(
                Str::lower((string) $request->input('email')).'|'.$request->ip().'|'.$this->appBucket($request)
            );

            return [
                Limit::perMinute(15)
                    ->by($this->ipBucket($request).'|login')
                    ->after(fn ($response) => $response->getStatusCode() >= 400),
                Limit::perMinute(10)->by($throttleKey),
            ];
        });

        // Per-app signup: 5/min per IP+app, plus 10/min per IP across all apps.
        //
        // Counted unconditionally, unlike login: the abuse here is mass account
        // creation, which succeeds, so counting only failures would leave it unbounded.
        RateLimiter::for('app-signup', function (Request $request) {
            return [
                Limit::perMinute(10)->by($this->ipBucket($request).'|signup'),
                Limit::perMinute(5)->by($this->ipBucket($request).'|'.$this->appBucket($request)),
            ];
        });

        // Per-app forgot-password: 3/min per IP+app, plus 5/min per IP across all apps.
        //
        // Also unconditional. This endpoint deliberately returns 200 for an unknown
        // address so it cannot be used to enumerate accounts, so there is no failure
        // status to key on, and the abuse is mail flooding a known address.
        RateLimiter::for('app-forgot-password', function (Request $request) {
            return [
                Limit::perMinute(5)->by($this->ipBucket($request).'|forgot'),
                Limit::perMinute(3)->by($this->ipBucket($request).'|'.$this->appBucket($request)),
            ];
        });
    }

    /**
     * The rate limit bucket for the calling address.
     *
     * IPv6 is allocated a /64 at a time — a residential line or a cheap VPS gets one —
     * so keying on the full address hands a single source 2^64 fresh buckets. Collapse
     * to the network so the backstop bounds a source rather than an address.
     */
    private function ipBucket(Request $request): string
    {
        $ip = (string) $request->ip();

        if (! str_contains($ip, ':')) {
            return $ip;
        }

        $packed = @inet_pton($ip);

        if ($packed === false || strlen($packed) !== 16) {
            return $ip;
        }

        return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }

    /**
     * The app portion of a narrow throttle key.
     *
     * ThrottleRequests runs before route model binding, so route('app') is normally the
     * raw URL segment rather than an App. Without normalising it, /apps/7, /apps/07 and
     * /apps/007 all reach the same app but occupy three separate buckets.
     */
    private function appBucket(Request $request): string
    {
        $app = $request->route('app');
        $id = is_object($app) ? $app->id : $app;

        return is_numeric($id) ? (string) (int) $id : (string) $id;
    }
}
