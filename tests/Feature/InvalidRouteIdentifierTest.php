<?php

use App\Models\User;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/*
|--------------------------------------------------------------------------
| N2 — identifiers that cannot be ids answer 404 NOT_FOUND, not 500
|--------------------------------------------------------------------------
|
| Every model-bound route parameter is a bigint primary key. On PostgreSQL a
| non-numeric segment made implicit binding fail with 22P02 (and an over-long
| number with 22003), which escaped as {"message":"Server Error"} with no code.
| The parameters are constrained in AppServiceProvider::register(), so such a
| segment matches no route and gets the documented 404 envelope.
|
*/

const N2_ID_PARAMETERS = [
    'app', 'collection', 'record', 'file', 'role',
    'appKey', 'appSession', 'appUser', 'installation', 'hook',
];

function n2OwnerWithApp(): array
{
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    return [$user, $app, $collection];
}

dataset('invalid api identifiers', [
    'app (management)' => ['GET', '/api/apps/my-app'],
    'app (management, update)' => ['PUT', '/api/apps/my-app'],
    'app (sdk)' => ['GET', '/api/apps/my-app/collections'],
    'app (public auth)' => ['POST', '/api/apps/my-app/auth/login'],
    'app (platform realtime)' => ['POST', '/api/apps/my-app/realtime/subscribe'],
    'app (platform functions)' => ['GET', '/api/apps/my-app/functions'],
    'app (analytics)' => ['GET', '/api/apps/my-app/analytics'],
    'app (plugin route)' => ['GET', '/api/apps/my-app/search'],
    'app (out of bigint range)' => ['GET', '/api/apps/99999999999999999999'],
    'collection' => ['GET', '/api/apps/{app}/collections/notes'],
    'collection (records)' => ['GET', '/api/apps/{app}/collections/notes/records'],
    'collection (migrations)' => ['GET', '/api/apps/{app}/collections/notes/migrations'],
    'record' => ['GET', '/api/apps/{app}/collections/{collection}/records/abc'],
    'record (update)' => ['PATCH', '/api/apps/{app}/collections/{collection}/records/abc'],
    'record (delete)' => ['DELETE', '/api/apps/{app}/collections/{collection}/records/abc'],
    'record (out of bigint range)' => ['GET', '/api/apps/{app}/collections/{collection}/records/12345678901234567890'],
    'file' => ['GET', '/api/apps/{app}/files/avatar.png'],
    'file (delete)' => ['DELETE', '/api/apps/{app}/files/avatar.png'],
    'role' => ['GET', '/api/apps/{app}/roles/admin'],
    'appKey' => ['POST', '/api/apps/{app}/keys/mz_key/revoke'],
    'appSession' => ['POST', '/api/apps/{app}/sessions/current/revoke'],
    'appUser' => ['POST', '/api/apps/{app}/app-users/ann@example.com/sessions/revoke'],
    'installation' => ['DELETE', '/api/apps/{app}/installations/device-token'],
    'hook' => ['PUT', '/api/apps/{app}/hooks/before-save'],
]);

test('an invalid identifier gets the 404 NOT_FOUND envelope', function (string $method, string $uri) {
    [$user, $app, $collection] = n2OwnerWithApp();

    $uri = str_replace(['{app}', '{collection}'], [(string) $app->id, (string) $collection->id], $uri);

    $response = $this->actingAs($user, 'sanctum')->json($method, $uri);

    $response->assertNotFound()
        ->assertExactJson([
            'success' => false,
            'message' => 'Resource not found.',
            'code' => 'NOT_FOUND',
        ]);
})->with('invalid api identifiers');

test('an invalid identifier gets 404 NOT_FOUND without credentials too', function () {
    $this->postJson('/api/apps/my-app/auth/login', ['email' => 'a@example.com', 'password' => 'x'])
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');

    $this->getJson('/api/apps/my-app/collections/notes/records')
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

test('an app is not addressed by its slug', function () {
    [$user, $app] = n2OwnerWithApp();

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->slug}")
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}")
        ->assertOk()
        ->assertJsonPath('data.slug', $app->slug);
});

test('a numeric id that does not exist is still 404 NOT_FOUND', function () {
    [$user, $app] = n2OwnerWithApp();

    $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/999999999/records/999999999")
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

test('dashboard pages answer 404 for an invalid identifier', function () {
    [$user, $app] = n2OwnerWithApp();

    $this->actingAs($user)->get('/apps/my-app')->assertNotFound();
    $this->actingAs($user)->get('/apps/my-app/overview')->assertNotFound();
    $this->actingAs($user)->get("/apps/{$app->id}/collections/notes")->assertNotFound();
    $this->actingAs($user)->get('/apps/my-app/auth/login')->assertNotFound();
});

test('the literal /apps/create page is not taken for an {app} id', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/apps/create')->assertOk();
});

test('every model-bound route parameter is constrained to digits', function () {
    $unconstrained = [];
    $checked = 0;

    /** @var RoutingRoute $route */
    foreach (Route::getRoutes() as $route) {
        foreach (array_intersect($route->parameterNames(), N2_ID_PARAMETERS) as $parameter) {
            $checked++;

            if (($route->wheres[$parameter] ?? null) !== '[0-9]{1,18}') {
                $unconstrained[] = implode('|', $route->methods())." {$route->uri()} {{$parameter}}";
            }
        }
    }

    expect($checked)->toBeGreaterThan(100)
        ->and($unconstrained)->toBe([]);
});
