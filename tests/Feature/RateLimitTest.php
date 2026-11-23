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

// N1: the JSON 429 is built by the exception renderer in bootstrap/app.php. It used to
// replace the throttle response with a fresh one and lose the headers the middleware sets.
test('sdk rate limit 429 keeps Retry-After and X-RateLimit headers', function () {
    Config::set('mozia.rate_limit.sdk_requests_per_minute', 1);

    $app = App::factory()->create();
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $appKey = AppKey::factory()->ofType(AppKeyType::Read)->create(['app_id' => $app->id]);
    $url = "/api/apps/{$app->id}/collections/{$collection->id}/records?limit=1";

    $this->withHeader('X-Mozia-Api-Key', $appKey->key_value)->getJson($url)->assertOk();

    $response = $this->withHeader('X-Mozia-Api-Key', $appKey->key_value)->getJson($url);

    $response->assertStatus(429)
        ->assertJsonPath('code', 'RATE_LIMIT')
        ->assertHeader('Retry-After')
        ->assertHeader('X-RateLimit-Limit', '1')
        ->assertHeader('X-RateLimit-Remaining', '0')
        ->assertHeader('X-RateLimit-Reset');

    $retryAfter = $response->headers->get('Retry-After');
    expect($retryAfter)->toMatch('/^\d+$/');
    expect((int) $retryAfter)->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
});

// A browser SDK on another origin can read only the headers CORS exposes; the N1 headers
// must be among them or a cross-origin page still cannot tell when to retry.
test('a cross-origin 429 exposes Retry-After and X-RateLimit headers to the browser', function () {
    Config::set('mozia.rate_limit.sdk_requests_per_minute', 1);

    $app = App::factory()->create();
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $appKey = AppKey::factory()->ofType(AppKeyType::Read)->create(['app_id' => $app->id]);
    $url = "/api/apps/{$app->id}/collections/{$collection->id}/records?limit=1";
    $headers = ['Origin' => 'https://customer-app.example', 'X-Mozia-Api-Key' => $appKey->key_value];

    $this->withHeaders($headers)->getJson($url)->assertOk();

    $response = $this->withHeaders($headers)->getJson($url);

    $response->assertStatus(429)->assertHeader('Retry-After');
    $exposed = array_map('trim', explode(',', strtolower((string) $response->headers->get('Access-Control-Expose-Headers'))));
    expect($exposed)->toContain('retry-after', 'x-ratelimit-limit', 'x-ratelimit-remaining', 'x-ratelimit-reset');
});

test('fixed throttle 429 on POST /api/cli/token keeps Retry-After', function () {
    $credentials = ['email' => 'nobody@example.com', 'password' => 'wrong-password'];

    foreach (range(1, 5) as $attempt) {
        $this->postJson('/api/cli/token', $credentials)->assertUnprocessable();
    }

    $response = $this->postJson('/api/cli/token', $credentials);

    $response->assertStatus(429)
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'RATE_LIMIT')
        ->assertHeader('X-RateLimit-Limit', '5')
        ->assertHeader('X-RateLimit-Remaining', '0');

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);
});
