<?php

// G13 realtime acceptance fixture (from REL-09): synthetic data only. Tokens go to $FIXTURE_OUT, never stdout.
use App\Enums\AppKeyType;
use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;

$admin = User::query()->forceCreate(['name' => 'RT Admin', 'email' => 'admin@mozia-rt.test', 'password' => 'Synthetic-Admin-Pass-1', 'is_super_admin' => true, 'email_verified_at' => now()]);
$app = App::query()->forceCreate(['name' => 'Realtime', 'slug' => 'rel09-realtime', 'owner_id' => $admin->id]);
$app->users()->attach($admin->id, ['role' => 'admin']);
$ann = AppUser::query()->forceCreate(['app_id' => $app->id, 'name' => 'Ann', 'email' => 'ann@mozia-rt.test', 'password' => bcrypt('Synthetic-Ann-1')]);
$bob = AppUser::query()->forceCreate(['app_id' => $app->id, 'name' => 'Bob', 'email' => 'bob@mozia-rt.test', 'password' => bcrypt('Synthetic-Bob-1')]);
$notes = Collection::query()->forceCreate(['app_id' => $app->id, 'name' => 'notes', 'schema' => null, 'app_user_permissions' => ['read' => true]]);
$vault = Collection::query()->forceCreate(['app_id' => $app->id, 'name' => 'vault', 'schema' => null, 'app_user_permissions' => ['read' => false]]);
$tokens = [];
foreach (['ann' => $ann, 'bob' => $bob] as $who => $user) {
    $raw = 'mz_session_'.bin2hex(random_bytes(16));
    AppSession::query()->forceCreate(['app_id' => $app->id, 'app_user_id' => $user->id, 'token_hash' => AppSession::hashToken($raw), 'expires_at' => now()->addDays(1)]);
    $tokens[$who] = $raw;
}
$key = AppKey::generateKeyValue(AppKeyType::MasterKey);
AppKey::query()->forceCreate(['app_id' => $app->id, 'name' => 'rt master', 'key_type' => AppKeyType::MasterKey, 'key_value' => $key, 'key_hash' => AppKey::hashKeyValue($key)]);
file_put_contents(getenv('FIXTURE_OUT'), json_encode(['app_id' => $app->id, 'notes' => $notes->id, 'vault' => $vault->id, 'ann_id' => $ann->id, 'bob_id' => $bob->id, 'tokens' => $tokens, 'master_key' => $key], JSON_PRETTY_PRINT));
echo "fixture ok\n";
