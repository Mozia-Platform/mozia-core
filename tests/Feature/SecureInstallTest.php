<?php

use App\Enums\AppKeyType;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;

/**
 * REL-05 -- a fresh Core install cannot be taken over, seeded with sample accounts, or
 * exposed to credentialed cross-origin reads.
 *
 * Before REL-05:
 *   - Fortify registration was always on, so anyone who reached /register got a Dashboard
 *     account and, with it, the right to create apps on the operator's server.
 *   - The only way to a platform administrator was `mozia:make-super-admin`, which
 *     promotes any existing account by email at any time and has no notion of an
 *     installation that is already initialized.
 *   - DatabaseSeeder created test@example.com / "password" in every environment.
 *   - `is_super_admin` was mass assignable.
 *   - CORS ran on the framework's implicit defaults, with nothing a deployment could set.
 */
function rel05Admin(string $email = 'root@ops.mozia-install.io'): array
{
    return ['--name' => 'Platform Owner', '--email' => $email];
}

function rel05Password(): string
{
    return 'Very-long-Pass-phrase-42!';
}

function rel05Bootstrap($test, array $options = [], ?string $password = null)
{
    $password ??= rel05Password();

    return $test->artisan('mozia:bootstrap-admin', $options + rel05Admin())
        ->expectsQuestion('Password', $password)
        ->expectsQuestion('Confirm password', $password);
}

/*
|--------------------------------------------------------------------------
| 1-4. First-administrator bootstrap
|--------------------------------------------------------------------------
*/

it('starts a fresh install with no account and no administrator', function (): void {
    $this->withoutVite();

    expect(User::query()->count())->toBe(0)
        ->and(User::query()->where('is_super_admin', true)->exists())->toBeFalse();

    // Nothing reachable over HTTP turns a visitor into an account, let alone an admin.
    $this->get('/register')->assertNotFound();
    $this->post('/register', ['name' => 'x', 'email' => 'x@ops.mozia-install.io', 'password' => 'p', 'password_confirmation' => 'p'])->assertNotFound();
    expect(User::query()->count())->toBe(0);
})->group('install');

it('creates exactly one verified platform administrator from the CLI', function (): void {
    rel05Bootstrap($this)
        ->expectsOutputToContain('Platform administrator created: root@ops.mozia-install.io')
        ->doesntExpectOutputToContain(rel05Password())
        ->assertSuccessful();

    $admin = User::query()->sole();

    expect($admin->email)->toBe('root@ops.mozia-install.io')
        ->and($admin->isSuperAdmin())->toBeTrue()
        ->and($admin->email_verified_at)->not->toBeNull()
        ->and(Hash::check(rel05Password(), $admin->password))->toBeTrue()
        ->and($admin->password)->not->toBe(rel05Password());

    // And that administrator can sign in through the ordinary login -- as JSON, the way
    // docs/GETTING_STARTED.md step 9 does it with curl.
    $this->postJson(route('login.store'), ['email' => $admin->email, 'password' => rel05Password()])
        ->assertOk()
        ->assertJsonPath('two_factor', false);
    $this->assertAuthenticatedAs($admin);
})->group('install');

it('refuses a second bootstrap without changing anything', function (): void {
    rel05Bootstrap($this)->assertSuccessful();

    $this->artisan('mozia:bootstrap-admin', rel05Admin('second@ops.mozia-install.io'))
        ->expectsOutputToContain('Mozia is already initialized')
        ->assertFailed();

    expect(User::query()->count())->toBe(1)
        ->and(User::query()->where('email', 'second@ops.mozia-install.io')->exists())->toBeFalse();
})->group('install');

it('never promotes an existing ordinary account', function (): void {
    $member = User::factory()->create(['email' => 'member@ops.mozia-install.io']);

    $this->artisan('mozia:bootstrap-admin', rel05Admin('member@ops.mozia-install.io'))
        ->expectsOutputToContain('already exists')
        ->assertFailed();

    expect($member->fresh()->isSuperAdmin())->toBeFalse()
        ->and(User::query()->count())->toBe(1);
})->group('install');

it('refuses while another bootstrap holds the installation lock', function (): void {
    // A second database session holds the lock, exactly as a concurrent bootstrap would:
    // PostgreSQL's advisory lock, or GET_LOCK on MySQL and MariaDB.
    $config = config('database.connections.'.config('database.default'));
    $postgres = $config['driver'] === 'pgsql';
    $dsn = ($postgres ? 'pgsql' : 'mysql').":host={$config['host']};port={$config['port']};dbname={$config['database']}";
    $other = new PDO($dsn, $config['username'], $config['password']);
    $key = \App\Console\Commands\BootstrapAdmin::LOCK_KEY;
    $name = $other->quote(\App\Console\Commands\BootstrapAdmin::LOCK_NAME);
    $other->query($postgres ? "SELECT pg_advisory_lock({$key})" : "SELECT GET_LOCK({$name}, 0)");

    try {
        $this->artisan('mozia:bootstrap-admin', rel05Admin())
            ->expectsOutputToContain('Another administrator bootstrap is running')
            ->assertFailed();
    } finally {
        $other->query($postgres ? "SELECT pg_advisory_unlock({$key})" : "SELECT RELEASE_LOCK({$name})");
    }

    expect(User::query()->count())->toBe(0);
})->group('install');

it('validates the administrator it creates', function (): void {
    $this->artisan('mozia:bootstrap-admin', rel05Admin('not-an-email'))
        ->assertFailed();

    $this->artisan('mozia:bootstrap-admin', rel05Admin())
        ->expectsQuestion('Password', 'short')
        ->expectsQuestion('Confirm password', 'short')
        ->doesntExpectOutputToContain('short')
        ->assertFailed();

    $this->artisan('mozia:bootstrap-admin', rel05Admin())
        ->expectsQuestion('Password', rel05Password())
        ->expectsQuestion('Confirm password', rel05Password().'x')
        ->assertFailed();

    expect(User::query()->count())->toBe(0);
})->group('install');

it('refuses a sample address for the administrator outside local and testing', function (): void {
    app()['env'] = 'production';

    try {
        foreach (['test@example.com', 'admin@example.org', 'root@mozia.test', 'a@b.localhost'] as $email) {
            $this->artisan('mozia:bootstrap-admin', rel05Admin($email))
                ->expectsOutputToContain('sample address')
                ->assertFailed();
        }
    } finally {
        app()['env'] = 'testing';
    }

    expect(User::query()->count())->toBe(0);
})->group('install');

/*
|--------------------------------------------------------------------------
| 5-7. Dashboard registration
|--------------------------------------------------------------------------
*/

it('keeps public registration closed by default, in the UI and on the endpoint', function (): void {
    $this->withoutVite();

    expect(config('mozia.registration.enabled'))->toBeFalse();

    $this->get('/register')->assertNotFound();
    $this->postJson('/register', [
        'name' => 'Visitor', 'email' => 'visitor@ops.mozia-install.io',
        'password' => rel05Password(), 'password_confirmation' => rel05Password(),
    ])->assertNotFound();

    expect(User::query()->where('email', 'visitor@ops.mozia-install.io')->exists())->toBeFalse();

    $this->get('/')->assertInertia(fn ($page) => $page->where('canRegister', false));
    $this->get(route('login'))->assertInertia(fn ($page) => $page->where('canRegister', false));
})->group('install');

it('opens registration only when explicitly enabled, rate-limited and never as an admin', function (): void {
    $this->withoutVite();
    config(['mozia.registration.enabled' => true]);

    $this->get('/register')->assertOk();
    $this->get('/')->assertInertia(fn ($page) => $page->where('canRegister', true));

    $this->post('/register', [
        'name' => 'Visitor', 'email' => 'visitor@ops.mozia-install.io',
        'password' => rel05Password(), 'password_confirmation' => rel05Password(),
        'is_super_admin' => true,
    ])->assertRedirect();

    expect(User::query()->where('email', 'visitor@ops.mozia-install.io')->sole()->isSuperAdmin())->toBeFalse();

    // A burst from one address is throttled.
    auth()->logout();
    $statuses = [];
    foreach (range(1, 8) as $i) {
        $statuses[] = $this->post('/register', [
            'name' => 'Burst', 'email' => "burst{$i}@ops.mozia-install.io",
            'password' => rel05Password(), 'password_confirmation' => rel05Password(),
        ])->status();
        auth()->logout();
    }

    expect($statuses)->toContain(429);
})->group('install');

it('keeps existing accounts able to sign in with registration closed', function (): void {
    $existing = User::factory()->create(['email' => 'existing@ops.mozia-install.io']);

    $this->post(route('login.store'), ['email' => $existing->email, 'password' => 'password'])
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($existing);
})->group('install');

it('does not let mass assignment grant platform administrator', function (): void {
    $user = User::query()->create([
        'name' => 'Mass', 'email' => 'mass@ops.mozia-install.io', 'password' => 'x', 'is_super_admin' => true,
    ]);

    expect($user->fresh()->isSuperAdmin())->toBeFalse();

    $user->update(['is_super_admin' => true]);
    expect($user->fresh()->isSuperAdmin())->toBeFalse();

    // The explicit operator command still works.
    $this->artisan('mozia:make-super-admin', ['email' => 'mass@ops.mozia-install.io'])->assertSuccessful();
    expect($user->fresh()->isSuperAdmin())->toBeTrue();

    $this->artisan('mozia:make-super-admin', ['email' => 'mass@ops.mozia-install.io', '--revoke' => true])->assertSuccessful();
    expect($user->fresh()->isSuperAdmin())->toBeFalse();
})->group('install');

/*
|--------------------------------------------------------------------------
| 8-10. Seeders
|--------------------------------------------------------------------------
*/

it('creates no sample account when seeding a production install', function (): void {
    app()['env'] = 'production';

    try {
        // How an operator seeds a server: --force answers the production confirmation.
        $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])
            ->expectsOutputToContain('Skipping development fixtures')
            ->assertSuccessful();
    } finally {
        app()['env'] = 'testing';
    }

    expect(User::query()->where('email', 'test@example.com')->exists())->toBeFalse()
        ->and(User::query()->count())->toBe(0);
})->group('install');

it('still seeds the development fixture in local and testing', function (): void {
    $this->seed(DatabaseSeeder::class);

    $fixture = User::query()->where('email', 'test@example.com')->sole();

    expect($fixture->isSuperAdmin())->toBeFalse();
})->group('install');

it('creates no account with a hardcoded password on a production setup path', function (): void {
    app()['env'] = 'production';

    try {
        $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])->assertSuccessful();
        $this->artisan('mozia:e2e-fixture')->assertFailed();
    } finally {
        app()['env'] = 'testing';
    }

    $withSamplePassword = User::query()->get()->filter(
        fn (User $u) => Hash::check('password', $u->password) || Hash::check('e2e-password-1234', $u->password),
    );

    expect($withSamplePassword)->toBeEmpty();
})->group('install');

/*
|--------------------------------------------------------------------------
| 11-13. CORS
|--------------------------------------------------------------------------
*/

it('answers an SDK browser origin by default without ever allowing credentials', function (): void {
    $app = App::factory()->create();
    $key = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id])->rawKey;

    $preflight = $this->call('OPTIONS', "/api/apps/{$app->id}/auth/login", [], [], [], [
        'HTTP_ORIGIN' => 'https://customer-app.example',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'x-mozia-app-key, content-type',
    ]);

    expect($preflight->getStatusCode())->toBeIn([200, 204])
        ->and($preflight->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($preflight->headers->has('Access-Control-Allow-Credentials'))->toBeFalse();

    $get = $this->withHeaders(['Origin' => 'https://customer-app.example', 'X-Mozia-App-Key' => $key])
        ->getJson("/api/apps/{$app->id}/collections");

    expect($get->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($get->headers->has('Access-Control-Allow-Credentials'))->toBeFalse();
})->group('install');

it('allows only the configured browser origins when a deployment restricts them', function (): void {
    config(['cors.allowed_origins' => ['https://app.customer-one.io']]);
    $app = App::factory()->create();

    $trusted = $this->call('OPTIONS', "/api/apps/{$app->id}/auth/login", [], [], [], [
        'HTTP_ORIGIN' => 'https://app.customer-one.io',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ]);
    expect($trusted->headers->get('Access-Control-Allow-Origin'))->toBe('https://app.customer-one.io')
        ->and($trusted->headers->has('Access-Control-Allow-Credentials'))->toBeFalse();

    $untrusted = $this->call('OPTIONS', "/api/apps/{$app->id}/auth/login", [], [], [], [
        'HTTP_ORIGIN' => 'https://attacker.invalid',
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
    ]);
    // The library answers with the one configured origin (or nothing); a browser then refuses
    // the read because it is not the page's origin. What must never happen is the attacker's
    // origin being echoed back, or a wildcard.
    expect($untrusted->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://attacker.invalid')
        ->and($untrusted->headers->get('Access-Control-Allow-Origin'))->not->toBe('*')
        ->and($untrusted->headers->has('Access-Control-Allow-Credentials'))->toBeFalse();

    // A server-side client sends no Origin at all and is not affected.
    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id])->rawKey;
    $this->withHeaders(['X-Mozia-App-Key' => $key])->getJson("/api/apps/{$app->id}/collections")->assertOk();
})->group('install');

it('declares a CORS policy that can never send credentials', function (): void {
    expect(config('cors.supports_credentials'))->toBeFalse()
        ->and(config('cors.paths'))->toBe(['api/*'])
        ->and(config('cors.allowed_origins'))->toBe(['*']);

    // The dashboard session is not a cross-origin credential: a foreign origin's request
    // carrying the session cookie gets no CORS grant to read the answer.
    $user = User::factory()->create();
    $response = $this->actingAs($user)->withHeaders(['Origin' => 'https://attacker.invalid'])->getJson('/api/apps');
    expect($response->headers->has('Access-Control-Allow-Credentials'))->toBeFalse();
})->group('install');

/*
|--------------------------------------------------------------------------
| 14. App users are a separate contract and keep working
|--------------------------------------------------------------------------
*/

it('leaves app-user signup and login untouched by the dashboard registration switch', function (): void {
    $app = App::factory()->create();
    $headers = ['X-Mozia-App-Key' => AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id])->rawKey];

    $this->postJson("/api/apps/{$app->id}/auth/signup", [
        'name' => 'End User', 'email' => 'end-user@ops.mozia-install.io',
        'password' => 'correct-horse-battery', 'password_confirmation' => 'correct-horse-battery',
    ], $headers)->assertCreated();

    $this->postJson("/api/apps/{$app->id}/auth/login", [
        'email' => 'end-user@ops.mozia-install.io', 'password' => 'correct-horse-battery',
    ], $headers)->assertOk();

    // An app user is not a dashboard user.
    expect(User::query()->where('email', 'end-user@ops.mozia-install.io')->exists())->toBeFalse()
        ->and(DB::table('app_users')->where('email', 'end-user@ops.mozia-install.io')->exists())->toBeTrue();
})->group('install');
