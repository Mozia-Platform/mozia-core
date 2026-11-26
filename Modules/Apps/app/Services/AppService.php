<?php

namespace Modules\Apps\app\Services;

use App\Enums\AppKeyType;
use App\Events\AppCreated;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Repositories\AppRepository;

class AppService
{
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
            $app = $this->repository->create([
                'name' => $data['name'],
                'slug' => Str::slug($data['name']),
                'owner_id' => $user->id,
                'description' => $data['description'] ?? null,
            ]);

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
            $updateData['slug'] = Str::slug($data['name']);
        }

        if (array_key_exists('description', $data)) {
            $updateData['description'] = $data['description'];
        }

        return $this->repository->update($app, $updateData);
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
