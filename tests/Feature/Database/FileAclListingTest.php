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

    // Never listed: a public file of another app, and a public file of this app that was
    // soft-deleted (here even the uploader's own).
    $otherApp = File::factory()->create(['app_id' => App::factory()->create()->id, 'acl' => ['read' => ['public' => true]]]);
    $deleted = File::factory()->create(['app_id' => $app->id, 'app_user_id' => $ann->id, 'acl' => ['read' => ['public' => true]]]);
    $deleted->delete();

    $expected = File::query()->where('app_id', $app->id)->get()
        ->filter(fn (File $file): bool => $file->canAppUserRead($a))
        ->pluck('id')->sort()->values()->all();

    $listed = app(FileService::class)->listForAppUser($app, $a, limit: 100);

    expect(collect($listed['items'])->pluck('id')->sort()->values()->all())->toBe($expected)
        ->and($listed['total'])->toBe(count($expected))
        // The model's answer, spelled out: public only as the JSON boolean, ids only as
        // JSON integers, in users or app_users.
        ->and(collect($listed['items'])->pluck('id')->intersect([$otherApp->id, $deleted->id])->all())->toBe([])
        ->and(File::withTrashed()->whereKey($deleted->id)->value('deleted_at'))->not->toBeNull()
        ->and($expected)->toBe(collect(['own', 'public true', 'users list', 'users object', 'app_users list'])
        ->map(fn (string $label): int => $ids[$label])->sort()->values()->all());
});

/*
| R-25-1: a file ACL stored with the escape \u0000 before 1.2.0. PostgreSQL's jsonb refuses
| it, and the listing reads files.acl as jsonb there; such an ACL is read as no grants
| instead of failing the listing. Uploads refuse NUL since 1.2.0 (O24).
*/
it('keeps listing when a stored file ACL holds a NUL key', function (): void {
    $app = App::factory()->create();
    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);

    $nul = File::factory()->create(['app_id' => $app->id, 'app_user_id' => $bob->id]);
    DB::update('UPDATE files SET acl = ? WHERE id = ?', ["{\"read\": {\"users\": {\"\\u0000\": {$ann->id}}}}", $nul->id]);
    $public = File::factory()->create(['app_id' => $app->id, 'app_user_id' => $bob->id, 'acl' => ['read' => ['public' => true]]]);

    $service = app(FileService::class);
    $forAnn = collect($service->listForAppUser($app, $ann->id, limit: 100)['items'])->pluck('id')->sort()->values()->all();
    $forBob = collect($service->listForAppUser($app, $bob->id, limit: 100)['items'])->pluck('id')->sort()->values()->all();

    $engine = app(\App\Support\Database\Dialect\DialectResolver::class)->for(DB::connection())->engine();

    // The uploader keeps the file everywhere, and the rest of the listing is unaffected.
    expect($forBob)->toBe(collect([$nul->id, $public->id])->sort()->values()->all());

    // PostgreSQL reads that ACL as no grants (fail closed); MySQL and MariaDB store and
    // read it, so there the listing still equals the model, which grants the id.
    expect($forAnn)->toBe($engine === \App\Support\Database\Dialect\Engine::Postgres
        ? [$public->id]
        : collect([$nul->id, $public->id])->sort()->values()->all());
});
