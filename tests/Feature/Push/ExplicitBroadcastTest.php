<?php

/*
 * B2.1 — POST /push/send requires EXPLICIT targeting. Missing/empty/invalid/conflicting targeting
 * is rejected (422); a send to every device must set broadcast=true, which cannot be combined with
 * another target. WRITTEN, NOT EXECUTED.
 *
 * A 422 means the request was rejected at targeting validation (before the engine). A 501
 * PUSH_UNAVAILABLE means targeting PASSED and the engine refused only because the test app has no
 * configured provider — i.e. the target was accepted.
 */

use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Modules\Apps\app\Models\App;

function broadcastApp(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    return [$owner, $app];
}

it('rejects a send with no target at all (never an implicit broadcast)', function () {
    Queue::fake();
    [$owner, $app] = broadcastApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", ['title' => 'Hi', 'body' => 'There'])
        ->assertStatus(422);
    Queue::assertNothingPushed();
});

it('rejects an empty target array', function () {
    [$owner, $app] = broadcastApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", ['title' => 'Hi', 'body' => 'x', 'app_user_ids' => []])
        ->assertStatus(422);
});

it('rejects conflicting targeting modes', function () {
    [$owner, $app] = broadcastApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", [
            'title' => 'Hi', 'body' => 'x',
            'installation_ids' => [1], 'app_user_ids' => [2],
        ])->assertStatus(422);
});

it('rejects broadcast combined with another target', function () {
    [$owner, $app] = broadcastApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", [
            'title' => 'Hi', 'body' => 'x',
            'broadcast' => true, 'channels' => ['ios'],
        ])->assertStatus(422);
});

it('accepts an explicit broadcast (passes targeting; engine 501 only for the missing provider)', function () {
    [$owner, $app] = broadcastApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", ['title' => 'Hi', 'body' => 'x', 'broadcast' => true])
        ->assertStatus(501)
        ->assertJsonPath('code', 'PUSH_UNAVAILABLE');
});

it('accepts a single explicit target (not a 422)', function () {
    [$owner, $app] = broadcastApp();

    $this->actingAs($owner, 'sanctum')
        ->postJson("/api/apps/{$app->id}/push/send", ['title' => 'Hi', 'body' => 'x', 'app_user_ids' => [1]])
        ->assertStatus(501)
        ->assertJsonPath('code', 'PUSH_UNAVAILABLE');
});
