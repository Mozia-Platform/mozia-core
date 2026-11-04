<?php

use App\Models\User;
use App\Support\Security\SensitiveDataRedactor;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

beforeEach(function (): void {
    config()->set('mozia.devtools.enabled', true);
});

test('query plans never echo a bound literal back to the caller', function (): void {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'schema' => null]);

    Record::factory()->count(3)->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['price' => 150, 'author' => ['name' => 'Perrine'], 'token' => 'mz_master_secret_value'],
    ]);

    $where = json_encode(['author.name' => 'Perrine', 'token' => 'mz_master_secret_value']);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson(
            "/api/apps/{$app->id}/devtools/query/explain?where=".urlencode($where),
            ['collection_id' => $collection->id],
        )->assertOk();

    // The plan is the dangerous surface: PostgreSQL inlines bound parameters into EXPLAIN output.
    $plan = json_encode($response->json('data.explain'));

    expect($plan)->not->toContain('Perrine')
        ->and($plan)->not->toContain('mz_master_secret_value')
        ->and($response->getContent())->not->toContain('Perrine')
        ->and($response->getContent())->not->toContain('mz_master_secret_value');
});

test('plan redaction keeps plan structure while removing quoted literals', function (): void {
    $redactor = app(SensitiveDataRedactor::class);

    $plan = $redactor->redactQueryPlan([
        ['QUERY PLAN' => 'Bitmap Heap Scan on records_default records  (cost=4.17..11.33 rows=1 width=120)'],
        ['QUERY PLAN' => "  Filter: (((data -> 'author'::text) ->> 'name'::text) = 'Perrine'::text)"],
        ['QUERY PLAN' => '  ->  Bitmap Index Scan on records_default_collection_id_created_at_idx'],
    ]);

    $text = json_encode($plan);

    expect($text)->not->toContain('Perrine')
        ->and($text)->toContain('Bitmap Heap Scan')
        ->and($text)->toContain('cost=4.17..11.33')
        ->and($text)->toContain('records_default_collection_id_created_at_idx');
});
