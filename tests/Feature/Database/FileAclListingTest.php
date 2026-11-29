<?php

use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Files\app\Models\File;
use Modules\Files\app\Services\FileService;

/**
 * An app user's file listing admits exactly the files File::canAppUserRead() admits, on
 * every engine, with each file's ACL as the engine stores it (raw JSON text written here).
 *
 * The listing used the query builder's `acl->read->public = true`, which MariaDB compares
 * as the text `true` against 1, so a public file was left out there; it read `read.users`
 * by JSON containment, which also takes `5.0` for 5; and it ignored `read.app_users`,
 * which the model honours. It now uses the record ACL's clauses (RecordAclSql).
 */
it('lists exactly the files the model lets an app user read', function (): void {
    $app = App::factory()->create();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);
    $a = $ann->id;

    // label => [uploader, raw ACL JSON or null]
    $layout = [
        'own' => [$ann, null],
        'other no acl' => [$bob, null],
        'public true' => [$bob, '{"read": {"public": true}}'],
        'public string' => [$bob, '{"read": {"public": "true"}}'],
        'public one' => [$bob, '{"read": {"public": 1}}'],
        'public false' => [$bob, '{"read": {"public": false}}'],
        'users list' => [$bob, "{\"read\": {\"users\": [{$a}]}}"],
        'users object' => [$bob, "{\"read\": {\"users\": {\"x\": {$a}}}}"],
        'users float' => [$bob, "{\"read\": {\"users\": [{$a}.0]}}"],
        'users string' => [$bob, "{\"read\": {\"users\": [\"{$a}\"]}}"],
        'app_users list' => [$bob, "{\"read\": {\"app_users\": [{$a}]}}"],
        'app_users other' => [$bob, "{\"read\": {\"app_users\": [{$bob->id}]}}"],
        'write only' => [$bob, "{\"write\": {\"users\": [{$a}]}}"],
        'read empty' => [$bob, '{"read": {}}'],
        'acl list' => [$bob, '["read"]'],
    ];

    $ids = [];

    foreach ($layout as $label => [$uploader, $acl]) {
        $file = File::factory()->create(['app_id' => $app->id, 'app_user_id' => $uploader->id, 'filename' => "{$label}.txt"]);
        DB::update('UPDATE files SET acl = ? WHERE id = ?', [$acl, $file->id]);
        $ids[$label] = $file->id;
    }

    $expected = File::query()->where('app_id', $app->id)->get()
        ->filter(fn (File $file): bool => $file->canAppUserRead($a))
        ->pluck('id')->sort()->values()->all();

    $listed = app(FileService::class)->listForAppUser($app, $a, limit: 100);

    expect(collect($listed['items'])->pluck('id')->sort()->values()->all())->toBe($expected)
        ->and($listed['total'])->toBe(count($expected))
        // The model's answer, spelled out: public only as the JSON boolean, ids only as
        // JSON integers, in users or app_users.
        ->and($expected)->toBe(collect(['own', 'public true', 'users list', 'users object', 'app_users list'])
        ->map(fn (string $label): int => $ids[$label])->sort()->values()->all());
});
