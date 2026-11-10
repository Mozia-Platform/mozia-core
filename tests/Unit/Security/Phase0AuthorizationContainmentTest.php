<?php

use App\Enums\AppKeyType;
use App\Exceptions\CloudCode\CloudCodeDisabledException;
use App\Models\CloudFunction;
use App\Models\CloudHook;
use App\Models\User;
use App\Services\CloudCode\HookExecutor;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Modules\Apps\app\Models\AppKey;
use Tests\Concerns\UsesSqliteTestDatabase;
use Tests\TestCase;

uses(TestCase::class, UsesSqliteTestDatabase::class);

beforeEach(function (): void {
    $this->useSqliteTestDatabase();
    $this->createCoreTestSchema();

    Schema::create('records', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
        $table->foreignId('collection_id')->constrained('collections')->cascadeOnDelete();
        $table->json('data')->nullable();
        $table->json('acl')->nullable();
        $table->unsignedBigInteger('created_by')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });

    Schema::create('cloud_functions', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
        $table->string('name');
        $table->text('code');
        $table->string('runtime')->default('php');
        $table->boolean('active')->default(true);
        $table->unsignedInteger('timeout')->default(30);
        $table->unsignedInteger('memory_limit')->default(128);
        $table->timestamps();
        $table->unique(['app_id', 'name']);
    });

    Schema::create('cloud_hooks', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
        $table->foreignId('collection_id')->constrained('collections')->cascadeOnDelete();
        $table->string('event_type');
        $table->string('function_name');
        $table->boolean('active')->default(true);
        $table->timestamps();
        $table->unique(['app_id', 'collection_id', 'event_type', 'function_name']);
    });

    Schema::create('api_request_logs', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
        $table->string('method')->nullable();
        $table->string('endpoint')->nullable();
        $table->unsignedSmallInteger('status_code')->default(200);
        $table->decimal('duration_ms', 10, 2)->nullable();
        $table->json('request_headers')->nullable();
        $table->json('request_body')->nullable();
        $table->json('response_body')->nullable();
        $table->string('ip_address')->nullable();
        $table->timestamp('created_at')->nullable();
    });

    Schema::create('record_versions', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('record_id');
        $table->foreignId('collection_id');
        $table->foreignId('app_id');
        $table->json('data')->nullable();
        $table->string('operation');
        $table->unsignedBigInteger('actor_id')->nullable();
        $table->timestamp('created_at')->nullable();
    });

    Schema::create('app_roles', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
        $table->string('name');
        $table->string('slug');
        $table->json('permissions');
        $table->boolean('is_system')->default(false);
        $table->timestamps();
    });

    Schema::create('app_user', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
        $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
        $table->string('role');
        $table->timestamps();
    });

    $this->fixture = $this->seedAppFixture();
});

afterEach(function (): void {
    $this->cleanupSqliteTestDatabase();
});

function phase0CreateKey(int $appId, AppKeyType $type, ?array $scopes = null): string
{
    $rawKey = AppKey::generateKeyValue($type);

    AppKey::query()->create([
        'app_id' => $appId,
        'name' => "Phase 0 {$type->value}",
        'key_type' => $type,
        'key_value' => $rawKey,
        'key_hash' => AppKey::hashKeyValue($rawKey),
        'scopes' => $scopes,
    ]);

    return $rawKey;
}

function phase0Function(int $appId, string $name = 'protectedFunction'): CloudFunction
{
    return CloudFunction::query()->create([
        'app_id' => $appId,
        'name' => $name,
        'code' => 'return "must-not-execute";',
        'active' => false,
    ]);
}

it('does not accept an application id as a credential', function (): void {
    $applicationId = phase0CreateKey($this->fixture['app_id'], AppKeyType::ApplicationId);

    $response = $this->getJson(
        "/api/apps/{$this->fixture['app_id']}/collections",
        ['X-Mozia-App-Key' => $applicationId],
    );

    $response->assertStatus(401)->assertJson([
        'success' => false,
        'code' => 'UNAUTHENTICATED',
    ]);
});

it('denies public client keys from creating cloud function source', function (AppKeyType $type): void {
    $publicKey = phase0CreateKey($this->fixture['app_id'], $type);

    $response = $this->postJson(
        "/api/apps/{$this->fixture['app_id']}/functions",
        ['name' => 'injected', 'code' => 'return "not-run";'],
        ['X-Mozia-Api-Key' => $publicKey],
    );

    $response->assertStatus(403)->assertJson([
        'success' => false,
        'code' => 'FORBIDDEN',
    ]);
    $this->assertDatabaseMissing('cloud_functions', [
        'app_id' => $this->fixture['app_id'],
        'name' => 'injected',
    ]);
})->with([
    'client key' => AppKeyType::ClientKey,
    'javascript key' => AppKeyType::JavascriptKey,
]);

it('denies public client keys from updating stored cloud function source', function (): void {
    $function = phase0Function($this->fixture['app_id']);
    $originalCode = $function->code;
    $publicKey = phase0CreateKey($this->fixture['app_id'], AppKeyType::JavascriptKey, []);

    $response = $this->putJson(
        "/api/apps/{$this->fixture['app_id']}/functions/{$function->name}",
        ['code' => 'return "changed";'],
        ['X-Mozia-Api-Key' => $publicKey],
    );

    $response->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
    expect($function->fresh()->code)->toBe($originalCode);
});

it('denies public keys from attaching hooks', function (): void {
    $function = phase0Function($this->fixture['app_id']);
    $publicKey = phase0CreateKey($this->fixture['app_id'], AppKeyType::ClientKey);

    $response = $this->postJson(
        "/api/apps/{$this->fixture['app_id']}/hooks",
        [
            'collection_id' => $this->fixture['collection_id'],
            'event_type' => 'beforeSave',
            'function_name' => $function->name,
        ],
        ['X-Mozia-Api-Key' => $publicKey],
    );

    $response->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
    $this->assertDatabaseCount('cloud_hooks', 0);
});

it('denies public keys before privileged cloud function invocation', function (): void {
    $function = phase0Function($this->fixture['app_id']);
    $publicKey = phase0CreateKey($this->fixture['app_id'], AppKeyType::JavascriptKey);

    $response = $this->postJson(
        "/api/apps/{$this->fixture['app_id']}/functions/{$function->name}",
        ['params' => []],
        ['X-Mozia-Api-Key' => $publicKey],
    );

    $response->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
});

it('denies a key that is missing the required capability', function (): void {
    $key = phase0CreateKey($this->fixture['app_id'], AppKeyType::RestApiKey, ['records.read']);

    $response = $this->postJson(
        "/api/apps/{$this->fixture['app_id']}/collections",
        ['name' => 'blocked'],
        ['X-Mozia-App-Key' => $key],
    );

    $response->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
    $this->assertDatabaseMissing('collections', ['name' => 'blocked']);
});

it('denies key authentication on an unmapped route even with null scopes', function (): void {
    Route::middleware('mozia.api-key')
        ->get('/api/_phase0/unmapped', fn () => response()->json(['unsafe' => true]))
        ->name('api.phase0.unmapped');

    $key = phase0CreateKey($this->fixture['app_id'], AppKeyType::RestApiKey);

    $response = $this->getJson('/api/_phase0/unmapped', ['X-Mozia-Api-Key' => $key]);

    $response->assertStatus(403)->assertJson([
        'success' => false,
        'code' => 'FORBIDDEN',
    ]);
});

it('allows a dashboard app owner to manage definitions but never execute them', function (): void {
    $owner = User::query()->findOrFail(DB::table('apps')->value('owner_id'));

    // REL-06: the owner passes the gate; creating a definition is then refused as unavailable.
    $create = $this->actingAs($owner, 'sanctum')->postJson(
        "/api/apps/{$this->fixture['app_id']}/functions",
        ['name' => 'managed', 'code' => 'return "stored-only";'],
    );

    $create->assertStatus(503)->assertJsonPath('code', 'CLOUD_CODE_DISABLED');

    DB::table('cloud_functions')->insert([
        'app_id' => $this->fixture['app_id'],
        'name' => 'managed',
        'code' => 'return "stored-only";',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $invoke = $this->actingAs($owner, 'sanctum')->postJson(
        "/api/apps/{$this->fixture['app_id']}/functions/managed",
        ['params' => []],
    );

    $invoke->assertStatus(503)->assertJson([
        'success' => false,
        'code' => 'CLOUD_CODE_DISABLED',
    ]);
});

it('allows only dashboard members with the cloud code management permission', function (): void {
    $adminId = DB::table('users')->insertGetId([
        'name' => 'Cloud Administrator',
        'email' => 'cloud-admin@example.test',
        'password' => 'not-used',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $viewerId = DB::table('users')->insertGetId([
        'name' => 'Cloud Viewer',
        'email' => 'cloud-viewer@example.test',
        'password' => 'not-used',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('app_roles')->insert([
        [
            'app_id' => $this->fixture['app_id'],
            'name' => 'Admin',
            'slug' => 'admin',
            'permissions' => json_encode(['cloud-code.manage' => true]),
            'is_system' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'app_id' => $this->fixture['app_id'],
            'name' => 'Viewer',
            'slug' => 'viewer',
            'permissions' => json_encode([]),
            'is_system' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);
    DB::table('app_user')->insert([
        [
            'app_id' => $this->fixture['app_id'],
            'user_id' => $adminId,
            'role' => 'admin',
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'app_id' => $this->fixture['app_id'],
            'user_id' => $viewerId,
            'role' => 'viewer',
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    $this->actingAs(User::query()->findOrFail($adminId), 'sanctum')
        ->postJson("/api/apps/{$this->fixture['app_id']}/functions", [
            'name' => 'admin-managed',
            'code' => 'return "stored-only";',
        ])
        // REL-06: past the permission check, refused as unavailable -- not as forbidden.
        ->assertStatus(503)
        ->assertJsonPath('code', 'CLOUD_CODE_DISABLED');

    $this->actingAs(User::query()->findOrFail($viewerId), 'sanctum')
        ->postJson("/api/apps/{$this->fixture['app_id']}/functions", [
            'name' => 'viewer-denied',
            'code' => 'return "stored-only";',
        ])
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');

    $this->assertDatabaseMissing('cloud_functions', ['name' => 'viewer-denied']);
});

it('fails closed before an active lifecycle hook can execute', function (): void {
    $function = phase0Function($this->fixture['app_id'], 'hooked');
    $function->update(['active' => true]);

    CloudHook::query()->create([
        'app_id' => $this->fixture['app_id'],
        'collection_id' => $this->fixture['collection_id'],
        'event_type' => CloudHook::EVENT_BEFORE_SAVE,
        'function_name' => $function->name,
        'active' => true,
    ]);

    $app = \Modules\Apps\app\Models\App::query()->findOrFail($this->fixture['app_id']);
    $collection = \Modules\Collections\app\Models\Collection::query()->findOrFail($this->fixture['collection_id']);

    expect(fn () => app(HookExecutor::class)->execute(
        $app,
        $collection,
        CloudHook::EVENT_BEFORE_SAVE,
        ['title' => 'unchanged'],
    ))->toThrow(CloudCodeDisabledException::class, CloudCodeDisabledException::MESSAGE);
});

it('preserves explicitly permitted public reads and server-side record writes', function (): void {
    $clientKey = phase0CreateKey($this->fixture['app_id'], AppKeyType::ClientKey);

    $this->getJson(
        "/api/apps/{$this->fixture['app_id']}/collections",
        ['X-Mozia-App-Key' => $clientKey],
    )->assertOk();

    $this->postJson(
        "/api/apps/{$this->fixture['app_id']}/collections/{$this->fixture['collection_id']}/records",
        ['data' => ['title' => 'Allowed server write']],
        ['X-Mozia-App-Key' => $this->fixture['sdk_key']],
    )->assertCreated();

    $this->assertDatabaseHas('records', [
        'app_id' => $this->fixture['app_id'],
        'collection_id' => $this->fixture['collection_id'],
    ]);
});
