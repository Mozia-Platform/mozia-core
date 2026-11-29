<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Database\Dialect\DialectResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * REL-05: create the first platform administrator of a fresh installation.
 *
 * Shell access to the server is the root of trust: nothing reachable over HTTP can make
 * an administrator. The command runs once -- an installation is initialized as soon as a
 * platform administrator exists -- and it only ever CREATES an account: an email that
 * already belongs to someone is refused, never promoted.
 *
 * Every refusal is decided before the password is asked for, and none of them changes
 * anything. The password is read from a hidden prompt or, for automation, from standard
 * input -- never from an argument, so it does not land in shell history or `ps`.
 *
 * Two concurrent runs are serialized by a database application lock held for the whole run
 * (the dialect's LockingSql: a PostgreSQL advisory lock, GET_LOCK on MySQL/MariaDB). The
 * second one is told another bootstrap is running. The account is written in one
 * transaction after re-checking under that lock, so an interrupted run leaves nothing
 * behind.
 *
 * Later administrators are managed with mozia:make-super-admin, which also needs shell
 * access.
 */
class BootstrapAdmin extends Command
{
    /** The advisory-lock key (PostgreSQL); any constant works as long as nothing else uses it. */
    public const LOCK_KEY = 7430150001;

    /** The same lock's name on MySQL and MariaDB (GET_LOCK). */
    public const LOCK_NAME = 'mozia:bootstrap-admin';

    protected $signature = 'mozia:bootstrap-admin
                            {--name= : Display name of the administrator}
                            {--email= : Email address the administrator signs in with}
                            {--password-stdin : Read the password from standard input instead of prompting}';

    protected $description = 'Create the first platform administrator of a fresh installation (runs once)';

    public function handle(): int
    {
        $name = trim((string) ($this->option('name') ?? $this->ask('Name')));
        $email = Str::lower(trim((string) ($this->option('email') ?? $this->ask('Email'))));

        $identity = Validator::make(['name' => $name, 'email' => $email], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
        ]);

        if ($identity->fails()) {
            return $this->refuse(...$identity->errors()->all());
        }

        if (! app()->environment(['local', 'testing']) && self::isSampleAddress($email)) {
            return $this->refuse('Refusing a sample address (example.com, .test, .localhost, ...) for the platform administrator outside the local and testing environments.');
        }

        if ($refusal = $this->initializationRefusal($email)) {
            return $this->refuse($refusal);
        }

        if (! $this->acquireLock()) {
            return $this->refuse('Another administrator bootstrap is running. Nothing was changed; try again when it has finished.');
        }

        try {
            $password = $this->readPassword();

            if ($password === null) {
                return $this->refuse('A password is required: enter it at the prompt, or pipe it in with --password-stdin.');
            }

            $rules = Validator::make($password, [
                'password' => ['required', 'string', 'min:12', Password::default(), 'confirmed'],
            ]);

            if ($rules->fails()) {
                return $this->refuse(...$rules->errors()->all());
            }

            $user = DB::transaction(function () use ($name, $email, $password): ?User {
                // Re-checked under the lock: the first check ran before it was held.
                if ($this->initializationRefusal($email) !== null) {
                    return null;
                }

                $user = (new User)->forceFill([
                    'name' => $name,
                    'email' => $email,
                    'password' => $password['password'],
                    'is_super_admin' => true,
                    'email_verified_at' => now(),
                ]);
                $user->save();

                return $user;
            });
        } finally {
            $this->releaseLock();
        }

        if ($user === null) {
            return $this->refuse('Mozia was initialized by another run. Nothing was changed.');
        }

        $this->info("Platform administrator created: {$user->email}");
        $this->line('Sign in at '.rtrim((string) config('app.url'), '/').'/login');

        return self::SUCCESS;
    }

    /**
     * Why this installation may not be bootstrapped with this email, or null if it may.
     */
    protected function initializationRefusal(string $email): ?string
    {
        if (User::query()->where('is_super_admin', true)->exists()) {
            return 'Mozia is already initialized: a platform administrator exists. Nothing was changed. Manage administrators with `php artisan mozia:make-super-admin`.';
        }

        if (User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            return 'A dashboard account with this email already exists. Bootstrap never promotes an existing account; nothing was changed.';
        }

        return null;
    }

    /**
     * @return array{password: string, password_confirmation: string}|null
     */
    protected function readPassword(): ?array
    {
        if ($this->option('password-stdin')) {
            $line = fgets(STDIN);

            return $line === false ? null : [
                'password' => rtrim($line, "\r\n"),
                'password_confirmation' => rtrim($line, "\r\n"),
            ];
        }

        if (! $this->input->isInteractive()) {
            return null;
        }

        return [
            'password' => (string) $this->secret('Password'),
            'password_confirmation' => (string) $this->secret('Confirm password'),
        ];
    }

    /**
     * RFC 2606 / 6761 reserved names: an address there is a sample, not an operator.
     */
    public static function isSampleAddress(string $email): bool
    {
        $domain = Str::lower(Str::after($email, '@'));

        foreach (['example.com', 'example.net', 'example.org'] as $sample) {
            if ($domain === $sample || str_ends_with($domain, '.'.$sample)) {
                return true;
            }
        }

        return $domain === 'localhost'
            || (bool) preg_match('/\.(test|example|invalid|localhost)$/', $domain);
    }

    protected function acquireLock(): bool
    {
        $dialect = app(DialectResolver::class)->for(DB::connection());

        // SQLite is not a supported production database; its single writer serializes the
        // transaction below on its own.
        if (! $dialect->engine()->isSupported()) {
            return true;
        }

        return $dialect->locks()->tryApplicationLock(DB::connection(), self::LOCK_KEY, self::LOCK_NAME);
    }

    protected function releaseLock(): void
    {
        $dialect = app(DialectResolver::class)->for(DB::connection());

        if ($dialect->engine()->isSupported()) {
            $dialect->locks()->releaseApplicationLock(DB::connection(), self::LOCK_KEY, self::LOCK_NAME);
        }
    }

    protected function refuse(string ...$messages): int
    {
        foreach ($messages as $message) {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
