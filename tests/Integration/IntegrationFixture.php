<?php

namespace Tests\Integration;

use App\Enums\AppKeyType;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Collections\app\Models\Collection;

/**
 * Committed fixtures for a running system.
 *
 * Every row here is written for real, because the application under test is another
 * process and cannot see an uncommitted transaction. `destroy()` removes what was made;
 * the app cascade takes the rest.
 */
class IntegrationFixture
{
    public User $owner;

    public App $app;

    public Collection $collection;

    public string $masterKey;

    public string $clientKey;

    public static function create(string $collectionName = 'notes', array $appUserPermissions = ['create' => true, 'read' => true, 'update' => true, 'delete' => true]): self
    {
        $fixture = new self;
        $suffix = Str::lower(Str::random(8));

        $fixture->owner = User::query()->create([
            'name' => 'Integration Owner',
            'email' => "owner+{$suffix}@integration.test",
            'password' => 'password',
        ]);

        $fixture->app = App::query()->create([
            'name' => "Integration App {$suffix}",
            'slug' => "integration-{$suffix}",
            'owner_id' => $fixture->owner->id,
        ]);
        $fixture->app->users()->attach($fixture->owner->id, ['role' => 'admin']);

        $fixture->collection = Collection::query()->create([
            'app_id' => $fixture->app->id,
            'name' => $collectionName,
            'schema' => ['fields' => [
                ['name' => 'title', 'type' => 'string'],
                ['name' => 'body', 'type' => 'text'],
            ]],
            'app_user_permissions' => $appUserPermissions,
        ]);

        $fixture->masterKey = 'mz_master_'.Str::random(32);
        $fixture->clientKey = 'mz_client_'.Str::random(32);

        foreach ([
            [AppKeyType::MasterKey, $fixture->masterKey, 'Integration Master Key'],
            [AppKeyType::ClientKey, $fixture->clientKey, 'Integration Client Key'],
        ] as [$type, $value, $name]) {
            AppKey::query()->create([
                'app_id' => $fixture->app->id,
                'name' => $name,
                'key_type' => $type->value,
                'key_value' => $value,
                'key_hash' => AppKey::hashKeyValue($value),
                'scopes' => [],
                'is_revoked' => false,
            ]);
        }

        return $fixture;
    }

    public function destroy(): void
    {
        // Cascades clear keys, collections, records, files, sessions and app users.
        $this->app->forceDelete();
        $this->owner->delete();
    }

    /**
     * A fresh client per request.
     *
     * Laravel's PendingRequest is stateful: reusing one carries the previous call's body
     * and format into the next, which is how a GET issued after a POST stops looking
     * like the request the server agreed to answer.
     */
    public static function http(): PendingRequest
    {
        return Http::timeout(30)->connectTimeout(5)->acceptJson();
    }

    /**
     * Mint a real app-user session, the way a signed-in SDK client holds one.
     */
    public static function session(int $appId, int $appUserId): string
    {
        $raw = 'mz_session_'.bin2hex(random_bytes(16));

        AppSession::query()->create([
            'app_id' => $appId,
            'app_user_id' => $appUserId,
            'token_hash' => AppSession::hashToken($raw),
            'expires_at' => now()->addDay(),
        ]);

        return $raw;
    }

    /** @return array<string, string> */
    public function masterHeaders(): array
    {
        return ['X-Mozia-App-Key' => $this->masterKey, 'Accept' => 'application/json'];
    }

    /** @return array<string, string> */
    public function clientHeaders(): array
    {
        return ['X-Mozia-App-Key' => $this->clientKey, 'Accept' => 'application/json'];
    }
}
