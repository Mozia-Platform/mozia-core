<?php

/*
 * ADR 0001 — the realtime broadcast payload carries the same AUTHORITATIVE author the REST read
 * exposes (RecordResource), so SEC-SENDER-02: a subscriber sees the Core-assigned author, never a
 * client-forgeable one. Exposed only when the collection's policy opts in (author.expose).
 */

use App\Jobs\BroadcastRealtimeEventJob;
use App\Support\PrincipalDTO;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

uses(RefreshDatabase::class);

function raePayload(BroadcastRealtimeEventJob $job, Record $record, PrincipalDTO $principal, App $app): array
{
    $m = new ReflectionMethod($job, 'recordPayload');
    $m->setAccessible(true);

    return $m->invoke($job, 'records.created', $record, $principal, $app);
}

it('realtime exposes the Core-assigned author when the policy opts in', function (): void {
    $app = App::factory()->create();
    $conversations = Collection::factory()->create(['app_id' => $app->id, 'name' => 'conversations']);
    $messages = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'messages',
        'access_policy' => [
            'version' => 1,
            'parent' => ['field' => 'conversation_id', 'collection_id' => $conversations->id, 'create_child' => 'read', 'child_read_acl' => 'reject'],
            'author' => ['expose' => true, 'field' => 'sender_id'],
        ],
    ]);
    $alice = AppUser::factory()->create(['app_id' => $app->id, 'name' => 'Alice']);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);

    $conversationId = DB::table('records')->insertGetId([
        'app_id' => $app->id, 'collection_id' => $conversations->id, 'data' => json_encode(['t' => 'c']),
        'acl' => json_encode(['read' => ['app_users' => [$alice->id, $bob->id]]]), 'created_by' => $alice->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    // Message authored by Alice; data.sender_id even if it had been forged is irrelevant — created_by wins.
    $msgId = DB::table('records')->insertGetId([
        'app_id' => $app->id, 'collection_id' => $messages->id,
        'data' => json_encode(['conversation_id' => $conversationId, 'sender_id' => $alice->id, 'body' => 'hi']),
        'acl' => json_encode(['read' => ['parent' => true]]), 'created_by' => $alice->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $record = Record::find($msgId);

    $job = new BroadcastRealtimeEventJob($app->id, $messages->id, 'records.created', ['id' => $msgId]);
    $payload = raePayload($job, $record, new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $bob->id), $app);

    expect($payload['record'])->toHaveKey('author')
        ->and($payload['record']['author']['id'])->toBe($alice->id)   // the authoritative author (created_by)
        ->and($payload['record']['author']['name'])->toBe('Alice');
});

it('realtime omits author on a collection without an author-exposing policy', function (): void {
    $app = App::factory()->create();
    $plain = Collection::factory()->create(['app_id' => $app->id, 'name' => 'plain']);
    $rid = DB::table('records')->insertGetId([
        'app_id' => $app->id, 'collection_id' => $plain->id, 'data' => json_encode(['x' => 1]), 'acl' => null,
        'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $job = new BroadcastRealtimeEventJob($app->id, $plain->id, 'records.created', ['id' => $rid]);
    $payload = raePayload($job, Record::find($rid), new PrincipalDTO(type: 'key', appId: $app->id), $app);

    expect($payload['record'])->not->toHaveKey('author'); // unchanged shape when no policy exposes an author
});
