<?php

namespace Tests\Feature\LifecycleHooks\Support;

use App\Enums\AppKeyType;
use App\Enums\Permission;
use App\Models\LifecycleHook;
use App\Models\User;
use App\Services\Webhooks\Transport\WebhookTransport;
use Illuminate\Support\Facades\Artisan;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;

/**
 * Shared scaffolding for the lifecycle hook management API feature tests. A ProgrammableTransport
 * stands in for the SSRF-safe transport so no real network traffic is made and the synthetic test
 * request can be scripted deterministically.
 */
final class LifecycleApiSupport
{
    /**
     * Run the additive lifecycle migrations (vendor is symlinked, so the test base_path is a
     * different checkout) and enable the feature, then bind the no-network transport.
     */
    public static function boot(): ProgrammableTransport
    {
        Artisan::call('migrate', [
            '--path' => dirname(__DIR__, 3).'/database/migrations',
            '--realpath' => true,
        ]);
        config()->set('mozia.lifecycle_hooks.available', true);

        $transport = new ProgrammableTransport;
        app()->instance(WebhookTransport::class, $transport);

        return $transport;
    }

    /** @return array{0: User, 1: App} */
    public static function ownedApp(): array
    {
        $owner = User::factory()->create();
        $app = App::factory()->create(['owner_id' => $owner->id]);
        $app->users()->attach($owner->id, ['role' => 'admin']);

        return [$owner, $app];
    }

    /**
     * A dashboard member of $app whose custom role grants exactly $permissions.
     *
     * @param  array<int, Permission>  $permissions
     */
    public static function member(App $app, array $permissions): User
    {
        $member = User::factory()->create();
        AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => 'lifecycle-role'], [
            'name' => 'Lifecycle role',
            'is_system' => false,
            'permissions' => array_fill_keys(
                array_map(fn (Permission $p): string => $p->value, $permissions),
                true,
            ),
        ]);
        $app->users()->attach($member->id, ['role' => 'lifecycle-role']);

        return $member;
    }

    /**
     * Mint an app key of a given type and return its raw value for the X-Mozia-Api-Key header.
     *
     * @param  array<int, string>|null  $scopes
     */
    public static function apiKey(App $app, AppKeyType $type, ?array $scopes = null): string
    {
        $raw = 'mz_test_'.bin2hex(random_bytes(16));
        AppKey::factory()->create([
            'app_id' => $app->id,
            'key_value' => $raw,
            'key_hash' => AppKey::hashKeyValue($raw),
            'key_type' => $type,
            'scopes' => $scopes,
            'is_revoked' => false,
        ]);

        return $raw;
    }

    /**
     * Persist a hook directly with a known plaintext secret (stored encrypted), bypassing the API so
     * redaction/rotation tests have a stable fixture.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function hook(App $app, array $overrides = [], string $secret = 'a1b2c3'): LifecycleHook
    {
        return LifecycleHook::create(array_merge([
            'app_id' => $app->id,
            'collection_id' => null,
            'event' => 'beforeCreate',
            'url' => 'https://example.com/hook',
            'signing_secret' => ['secret' => $secret],
            'secret_version' => 1,
            'active' => true,
            'priority' => 0,
            'transform_allowed' => false,
        ], $overrides));
    }
}
