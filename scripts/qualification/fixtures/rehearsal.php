<?php

// G8 restore rehearsal fixture (from REL-08): synthetic data only. Writes the synthetic tokens it
// needs for post-restore checks to $FIXTURE_OUT (scratch), never to stdout.
use App\Enums\AppKeyType;
use App\Models\AppPlugin;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Files\app\Models\File;
use Modules\Records\app\Models\Record;

$out = [];
$admin = User::query()->where('is_super_admin', true)->firstOrFail();
$admin->forceFill(['two_factor_secret' => encrypt('SYNTHETIC2FASECRETXYZ'), 'two_factor_recovery_codes' => encrypt(json_encode(['rc-synthetic-1']))])->save();
$member = User::query()->forceCreate(['name' => 'Member', 'email' => 'member@mozq-rehearsal.test', 'password' => 'Synthetic-Member-Pass-1']);

foreach (['alpha', 'beta'] as $n => $slug) {
    $app = App::query()->forceCreate(['name' => ucfirst($slug), 'slug' => "rehearsal-{$slug}", 'owner_id' => $admin->id]);
    $app->users()->attach($admin->id, ['role' => 'admin']);
    if ($slug === 'alpha') {
        AppRole::query()->create(['app_id' => $app->id, 'name' => 'Reader', 'slug' => 'reader', 'permissions' => ['records.read' => true], 'is_system' => false]);
        $app->users()->attach($member->id, ['role' => 'reader']);
    }
    $ann = AppUser::query()->forceCreate(['app_id' => $app->id, 'name' => 'Ann', 'email' => "ann@{$slug}.mozq-rehearsal.test", 'password' => bcrypt('Synthetic-Ann-1')]);
    $bob = AppUser::query()->forceCreate(['app_id' => $app->id, 'name' => 'Bob', 'email' => "bob@{$slug}.mozq-rehearsal.test", 'password' => bcrypt('Synthetic-Bob-1')]);
    $collection = Collection::query()->forceCreate(['app_id' => $app->id, 'name' => 'notes', 'schema' => null, 'app_user_permissions' => ['read' => true]]);
    $ids = [];
    foreach ([
        'public' => ['read' => ['public' => true]],
        'ann-only' => ['read' => ['app_users' => [$ann->id]]],
        'bob-only' => ['read' => ['app_users' => [$bob->id]]],
        'restricted' => ['read' => ['public' => false]],
        'reader-role' => ['read' => ['roles' => ['reader']]],
    ] as $label => $acl) {
        $r = Record::query()->forceCreate(['app_id' => $app->id, 'collection_id' => $collection->id, 'data' => ['label' => $label, 'app' => $slug], 'acl' => $acl]);
        $ids[$label] = $r->id;
        DB::table('record_versions')->insert(['record_id' => $r->id, 'collection_id' => $collection->id, 'app_id' => $app->id, 'data' => json_encode(['label' => $label, 'v' => 0]), 'operation' => 'created', 'created_at' => now()->subDay()]);
    }
    $tokens = [];
    foreach (['ann' => $ann, 'bob' => $bob] as $who => $user) {
        $raw = 'mz_session_'.bin2hex(random_bytes(16));
        AppSession::query()->forceCreate(['app_id' => $app->id, 'app_user_id' => $user->id, 'token_hash' => AppSession::hashToken($raw), 'expires_at' => now()->addDays(30)]);
        $tokens[$who] = $raw;
    }
    $key = AppKey::generateKeyValue(AppKeyType::MasterKey);
    AppKey::query()->forceCreate(['app_id' => $app->id, 'name' => 'rehearsal master', 'key_type' => AppKeyType::MasterKey, 'key_value' => $key, 'key_hash' => AppKey::hashKeyValue($key)]);
    AppPlugin::query()->create(['app_id' => $app->id, 'plugin_id' => 'rate-limit', 'enabled' => true, 'config' => ['requests_per_minute' => 100 + $n, 'synthetic_secret' => "plugin-secret-{$slug}"]]);
    foreach (range(1, 3) as $i) {
        $path = "apps/{$app->id}/files/{$slug}-{$i}.bin";
        Storage::disk('local')->put($path, random_bytes(2048 * $i));
        File::query()->forceCreate(['app_id' => $app->id, 'app_user_id' => $ann->id, 'filename' => "{$slug}-{$i}.bin", 'path' => $path, 'mime_type' => 'application/octet-stream', 'size' => 2048 * $i, 'disk' => 'local', 'acl' => ['read' => ['public' => false]]]);
    }
    foreach (range(1, 20) as $i) {
        DB::table('api_request_logs')->insert(['app_id' => $app->id, 'method' => 'GET', 'endpoint' => "api/apps/{$app->id}/collections", 'status_code' => 200, 'duration_ms' => 3, 'created_at' => now()->subDays($i)]);
    }
    $out[$slug] = ['app_id' => $app->id, 'collection_id' => $collection->id, 'records' => $ids, 'tokens' => $tokens, 'master_key' => $key];
}
file_put_contents(getenv('FIXTURE_OUT'), json_encode($out, JSON_PRETTY_PRINT));
echo "fixture ok\n";
