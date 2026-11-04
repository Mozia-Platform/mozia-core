<?php

namespace App\Console\Commands;

use App\Enums\Permission;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * Deterministic fixtures for the QA-03 browser suite.
 *
 * Playwright runs in Node and the application is PHP, so the browser cannot be asked to
 * set up a tenant it is then meant to test the boundaries of: a member who is *supposed*
 * to have no permissions cannot be created through a UI that requires permissions. This
 * command provisions that world directly and prints it as JSON for the global setup.
 *
 * Everything it writes is namespaced `e2e-...`, so a run clears its own world and
 * nothing else -- it never truncates a table.
 */
class E2EFixtureCommand extends Command
{
    protected $signature = 'mozia:e2e-fixture {--json : Print the fixture as JSON}';

    protected $description = 'Provision deterministic browser-test fixtures (integration environment only)';

    public const PASSWORD = 'e2e-password-1234';

    public function handle(): int
    {
        // Same two guards as the integration suite: an environment that has not declared
        // itself disposable does not get its data rewritten.
        if (! app()->environment('integration')) {
            $this->error('mozia:e2e-fixture runs only in the integration environment.');

            return self::FAILURE;
        }

        if (env('MOZIA_INTEGRATION') !== true && env('MOZIA_INTEGRATION') !== 'true') {
            $this->error('MOZIA_INTEGRATION is not true. Refusing to write fixtures.');

            return self::FAILURE;
        }

        $database = (string) DB::connection()->getDatabaseName();

        if (! str_contains($database, 'integration') && ! str_contains($database, 'test')) {
            $this->error("Refusing to write fixtures to database '{$database}'.");

            return self::FAILURE;
        }

        $fixture = DB::transaction(fn (): array => $this->provision());

        if ($this->option('json')) {
            $this->line(json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info('E2E fixtures provisioned.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    protected function provision(): array
    {
        $this->clearPreviousRun();

        $owner = $this->user('e2e-owner@mozia.test', 'E2E Owner');
        $manager = $this->user('e2e-manager@mozia.test', 'E2E Manager');
        $reader = $this->user('e2e-reader@mozia.test', 'E2E Reader');
        $nobody = $this->user('e2e-nobody@mozia.test', 'E2E Nobody');
        $outsider = $this->user('e2e-outsider@mozia.test', 'E2E Outsider');
        // AUTH-04: holds `app_users.read` and nothing else that matters here.
        $support = $this->user('e2e-support@mozia.test', 'E2E Support');

        $app = $this->app('E2E Primary', 'e2e-primary', $owner);
        $neighbour = $this->app('E2E Neighbour', 'e2e-neighbour', $outsider);

        $app->users()->attach($owner->id, ['role' => 'admin']);
        $neighbour->users()->attach($outsider->id, ['role' => 'admin']);

        // The three dashboard roles DATA-02 is about: one that may manage records, one
        // that may only read them, and one that holds nothing at all.
        $this->role($app, 'e2e-manager', 'E2E Manager', [
            Permission::CollectionsRead, Permission::CollectionsCreate,
            Permission::RecordsRead, Permission::RecordsCreate,
            Permission::RecordsUpdate, Permission::RecordsDelete,
            Permission::FilesRead, Permission::FilesUpload, Permission::FilesDelete,
        ]);
        $this->role($app, 'e2e-reader', 'E2E Reader', [
            Permission::CollectionsRead, Permission::RecordsRead, Permission::FilesRead,
        ]);
        $this->role($app, 'e2e-nobody', 'E2E Nobody', []);
        $this->role($app, 'e2e-support', 'E2E Support', [
            Permission::RecordsRead, Permission::AppUsersRead,
        ]);

        $app->users()->attach($manager->id, ['role' => 'e2e-manager']);
        $app->users()->attach($reader->id, ['role' => 'e2e-reader']);
        $app->users()->attach($nobody->id, ['role' => 'e2e-nobody']);
        $app->users()->attach($support->id, ['role' => 'e2e-support']);

        // A real end user, so the roster pages have personal data to withhold.
        $endUser = AppUser::query()->create([
            'app_id' => $app->id,
            'name' => 'E2E End User',
            'email' => 'e2e-end-user@customer.test',
            'password' => self::PASSWORD,
        ]);

        $collection = Collection::query()->create([
            'app_id' => $app->id,
            'name' => 'e2e_notes',
            'schema' => ['fields' => [
                ['name' => 'title', 'type' => 'string'],
                ['name' => 'body', 'type' => 'text'],
            ]],
            'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
        ]);

        $neighbourCollection = Collection::query()->create([
            'app_id' => $neighbour->id,
            'name' => 'e2e_neighbour_notes',
            'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
        ]);

        $visible = Record::query()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
            'data' => ['title' => 'E2E-VISIBLE-TITLE', 'body' => 'readable by everyone who may read records'],
        ]);

        // A record whose `body` is hidden from the reader by name. The browser suite
        // asserts it is absent from the serialized Inertia payload, not merely unpainted.
        $redacted = Record::query()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
            'data' => ['title' => 'E2E-REDACTED-HOLDER', 'body' => 'E2E-HIDDEN-BODY-VALUE'],
            'acl' => ['read' => ['public' => true], 'field_access' => [
                'hidden_fields' => ['dashboard_users' => [(string) $reader->id => ['body']]],
            ]],
        ]);

        Record::query()->create([
            'app_id' => $neighbour->id,
            'collection_id' => $neighbourCollection->id,
            'data' => ['title' => 'E2E-NEIGHBOUR-SECRET'],
        ]);

        return [
            'password' => self::PASSWORD,
            'users' => [
                'owner' => $owner->email,
                'manager' => $manager->email,
                'reader' => $reader->email,
                'nobody' => $nobody->email,
                'outsider' => $outsider->email,
                'support' => $support->email,
            ],
            'app_user' => ['id' => $endUser->id, 'name' => $endUser->name, 'email' => $endUser->email],
            'app' => ['id' => $app->id, 'name' => $app->name, 'slug' => $app->slug],
            'neighbour' => [
                'id' => $neighbour->id,
                'collection_id' => $neighbourCollection->id,
            ],
            'collection' => ['id' => $collection->id, 'name' => $collection->name],
            'records' => [
                'visible' => $visible->id,
                'redacted' => $redacted->id,
                'hidden_value' => 'E2E-HIDDEN-BODY-VALUE',
            ],
        ];
    }

    /**
     * Remove only what a previous run of this command created. Deliberately not a
     * truncate: the suite shares its database with whatever else the environment holds.
     */
    protected function clearPreviousRun(): void
    {
        App::withTrashed()->whereIn('slug', ['e2e-primary', 'e2e-neighbour'])->forceDelete();
        User::query()->where('email', 'like', 'e2e-%@mozia.test')->delete();
    }

    protected function user(string $email, string $name): User
    {
        return User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => self::PASSWORD,
            'email_verified_at' => now(),
        ]);
    }

    protected function app(string $name, string $slug, User $owner): App
    {
        return App::query()->create(['name' => $name, 'slug' => $slug, 'owner_id' => $owner->id]);
    }

    /**
     * @param  array<Permission>  $permissions
     */
    protected function role(App $app, string $slug, string $name, array $permissions): void
    {
        AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => $slug], [
            'name' => $name,
            'is_system' => false,
            'permissions' => array_fill_keys(
                array_map(static fn (Permission $p): string => $p->value, $permissions),
                true,
            ),
        ]);
    }
}
