<?php

/*
 * The writer half of tests/Feature/Database/RestrictDeleteIsolationTest.php, in its own
 * PHP process with its own database connection. Not a test itself.
 *
 * Does what a record write through a ruled relation does, and stops before it commits:
 * locks the target FOR SHARE (as RelationWriteLocks does), inserts a record that
 * references it, then waits on the test's barrier and only then commits.
 *
 *   argv[1] name     how this session identifies itself (RaceLocks::identify)
 *   argv[2] barrier  barrier key to wait on before committing
 *   argv[3] app id, argv[4] referencing collection id, argv[5] target record id
 *
 * Prints {"committed": true, "id": <inserted record id>}.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\RaceLocks;

require __DIR__.'/../../vendor/autoload.php';

[, $name, $barrier, $appId, $collectionId, $targetId] = $argv;

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
RaceLocks::identify(DB::connection(), $name);

DB::beginTransaction();

DB::table('records')->where('id', (int) $targetId)->sharedLock()->first(['id']);

$id = DB::table('records')->insertGetId([
    'app_id' => (int) $appId,
    'collection_id' => (int) $collectionId,
    'data' => json_encode(['title' => 'written during the delete', 'customer' => (int) $targetId]),
    'created_at' => now(),
    'updated_at' => now(),
]);

RaceLocks::waitOn(DB::connection(), (int) $barrier);

DB::commit();

fwrite(STDOUT, json_encode(['committed' => true, 'id' => $id]));
