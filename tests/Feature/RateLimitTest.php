<?php

use App\Enums\AppKeyType;
use Illuminate\Support\Facades\Config;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Collections\app\Models\Collection;

uses()->group('rate-limit');

test('sdk rate limit returns 429 with RATE_LIMIT code', function () {
    Config::set('mozia.rate_limit.sdk_requests_per_minute', 2);

    $app = App::factory()->create();
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $appKey = AppKey::factory()->ofType(AppKeyType::Read)->create(['app_id' => $app->id]);

    $response1 = $this->withHeader('X-Mozia-Api-Key', $appKey->key_value)
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?limit=1");
    $response1->assertOk();

    $response2 = $this->withHeader('X-Mozia-Api-Key', $appKey->key_value)
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?limit=1");
    $response2->assertOk();

    $response3 = $this->withHeader('X-Mozia-Api-Key', $appKey->key_value)
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?limit=1");
    $response3->assertStatus(429)
        ->assertJson([
            'success' => false,
            'message' => 'Rate limit exceeded',
            'code' => 'RATE_LIMIT',
        ]);
});
