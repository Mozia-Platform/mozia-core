<?php

namespace Modules\Apps\app\Services;

use App\Enums\AppKeyType;
use App\Events\AppCreated;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Repositories\AppRepository;

class AppService
{
    /**
     * Inserts tried before a slug collision is reported as a validation error.
     */
    protected const SLUG_ATTEMPTS = 5;

    public function __construct(
        protected AppRepository $repository,
    ) {}

    /**
     * Get paginated apps for a user.
     *
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int}
     */
    public function listForUser(User $user, int $limit = 20, int $skip = 0): array
    {
        return $this->repository->paginateForUser($user, $limit, $skip);
    }

    /**
     * Create a new app for the given user.
     *
     * @param  array{name: string, description?: string, with_server_key?: bool}  $data
     */
    public function create(User $user, array $data): App
    {
        return $this->provision($user, $data)['app'];
    }

    /**
     * Create an app together with its first keys, in one transaction.
     *
     * Every new app gets exactly one public client key, named "Default client key"; a
     * server key ("Server key", rest_api_key) is issued only when `with_server_key` is
     * true. The raw values are on the returned keys ($rawKey) for the caller to show
     * once; only their hashes are stored. No other key type is created implicitly:
     * master, webhook, file, .NET and JavaScript keys, and the application id, are
     * issued on request through the keys API.
     *
     * @param  array{name: string, description?: string, with_server_key?: bool}  $data
     * @return array{app: App, keys: list<AppKey>}
     */
    public function provision(User $user, array $data): array
    {
        $result = DB::transaction(function () use ($user, $data): array {
            $app = $this->withFreeSlug($data['name'], fn (string $slug): App => $this->repository->create([
                'name' => $data['name'],
                'slug' => $slug,
                'owner_id' => $user->id,
                'description' => $data['description'] ?? null,
            ]));

            // Default roles are auto-seeded via App::booted() event

            $this->repository->addUser($app, $user, 'admin');

            $keys = [AppKey::issue($app, AppKeyType::ClientKey, ['name' => 'Default client key'])];

            if (($data['with_server_key'] ?? false) === true) {
                $keys[] = AppKey::issue($app, AppKeyType::RestApiKey, ['name' => 'Server key']);
            }

            return ['app' => $app, 'keys' => $keys];
        });

        event(new AppCreated($result['app']));

        return $result;
    }

    /**
     * Update an existing app.
     *
     * @param  array{name?: string, description?: string}  $data
     */
    public function update(App $app, array $data): App
    {
        $updateData = [];

        if (isset($data['name'])) {
            $updateData['name'] = $data['name'];
        }

        if (array_key_exists('description', $data)) {
            $updateData['description'] = $data['description'];
        }

        // A rename keeps the slug when the new name maps to it (or to the same base as
        // the current name); otherwise the app gets a free slug for the new name.
        $base = isset($data['name']) ? App::baseSlug($data['name']) : null;

        if ($base === null || $base === $app->slug || $base === App::baseSlug($app->name)) {
            return $this->repository->update($app, $updateData);
        }

        return $this->withFreeSlug($data['name'], fn (string $slug): App => $this->repository->update(
            $app,
            [...$updateData, 'slug' => $slug],
        ));
    }

    /**
     * Run a write that stores $name's slug, with a slug no app holds.
     *
     * `apps.slug` is unique across every app, deleted ones included, and stays the source
     * of truth. The base slug is used when no app (deleted or not) holds it; otherwise,
     * and after a unique violation from a concurrent write, the base gets a random
     * six-character suffix. A random suffix rather than a counter, so a slug does not
     * tell how many other apps -- anyone's, or deleted ones -- share the name. Each
     * attempt runs in its own transaction (a savepoint inside an outer one), since on
     * PostgreSQL a failed statement aborts the enclosing transaction.
     *
     * @template T
     *
     * @param  callable(string): T  $write
     * @return T
     *
     * @throws ValidationException when every attempt collided
     */
    protected function withFreeSlug(string $name, callable $write): mixed
    {
        $base = App::baseSlug($name);

        for ($attempt = 0; $attempt < self::SLUG_ATTEMPTS; $attempt++) {
            $slug = $attempt === 0 && ! App::withTrashed()->where('slug', $base)->exists()
                ? $base
                : App::slugStem($base).'-'.Str::lower(Str::random(6));

            try {
                return DB::transaction(fn () => $write($slug));
            } catch (UniqueConstraintViolationException $e) {
                if (! str_contains($e->getMessage(), 'apps_slug_unique') && ! str_contains($e->getMessage(), 'apps.slug')) {
                    throw $e;
                }
            }
        }

        throw ValidationException::withMessages([
            'name' => 'Could not reserve a unique slug for this app name. Please try again.',
        ]);
    }

    /**
     * Delete an app.
     */
    public function delete(App $app): bool
    {
        return $this->repository->delete($app);
    }

    /**
     * Add a member to the app.
     */
    public function addMember(App $app, User $user, string $role = 'viewer'): void
    {
        $this->repository->addUser($app, $user, $role);
    }
}
