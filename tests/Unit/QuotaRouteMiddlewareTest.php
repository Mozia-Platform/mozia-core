<?php

use App\Contracts\QuotaServiceInterface;
use Tests\Concerns\UsesSqliteTestDatabase;
use Tests\TestCase;

uses(TestCase::class, UsesSqliteTestDatabase::class);

beforeEach(function (): void {
    $this->useSqliteTestDatabase();
    $this->createCoreTestSchema();
    $this->fixture = $this->seedAppFixture();

    config()->set('billing.enabled', true);
});

afterEach(function (): void {
    $this->cleanupSqliteTestDatabase();
});

it('enforces request quotas on app-scoped collection reads', function (): void {
    $mock = \Mockery::mock(QuotaServiceInterface::class);
    $mock->shouldReceive('checkQuota')
        ->once()
        ->with(\Mockery::on(fn ($app) => $app->id === $this->fixture['app_id']), 'request')
        ->andReturn(['metric' => 'requests', 'limit' => 10, 'current' => 10]);
    $mock->shouldReceive('checkStorageQuotaForUpload')->zeroOrMoreTimes()->andReturnNull();

    $this->app->instance(QuotaServiceInterface::class, $mock);

    $response = $this->getJson(
        "/api/apps/{$this->fixture['app_id']}/collections",
        ['X-Mozia-App-Key' => $this->fixture['sdk_key']]
    );

    $response->assertStatus(429)
        ->assertJson([
            'code' => 'QUOTA_EXCEEDED',
            'metric' => 'requests',
        ]);
});

it('enforces record creation quotas on the real record create route', function (): void {
    $mock = \Mockery::mock(QuotaServiceInterface::class);
    $mock->shouldReceive('checkQuota')
        ->once()
        ->with(\Mockery::on(fn ($app) => $app->id === $this->fixture['app_id']), 'record_create')
        ->andReturn(['metric' => 'records', 'limit' => 100, 'current' => 100]);
    $mock->shouldReceive('checkStorageQuotaForUpload')->zeroOrMoreTimes()->andReturnNull();

    $this->app->instance(QuotaServiceInterface::class, $mock);

    $response = $this->postJson(
        "/api/apps/{$this->fixture['app_id']}/collections/{$this->fixture['collection_id']}/records",
        ['title' => 'Blocked by quota'],
        ['X-Mozia-App-Key' => $this->fixture['sdk_key']]
    );

    $response->assertStatus(429)
        ->assertJson([
            'code' => 'QUOTA_EXCEEDED',
            'metric' => 'records',
        ]);
});

it('enforces file upload quotas on the real upload route', function (): void {
    $mock = \Mockery::mock(QuotaServiceInterface::class);
    $mock->shouldReceive('checkQuota')
        ->once()
        ->with(\Mockery::on(fn ($app) => $app->id === $this->fixture['app_id']), 'file_upload')
        ->andReturn(['metric' => 'storage', 'limit' => 1024, 'current' => 1024]);
    $mock->shouldReceive('checkStorageQuotaForUpload')->zeroOrMoreTimes()->andReturnNull();

    $this->app->instance(QuotaServiceInterface::class, $mock);

    $response = $this->postJson(
        "/api/apps/{$this->fixture['app_id']}/files",
        [],
        ['X-Mozia-App-Key' => $this->fixture['sdk_key']]
    );

    $response->assertStatus(429)
        ->assertJson([
            'code' => 'QUOTA_EXCEEDED',
            'metric' => 'storage',
        ]);
});

it('enforces realtime quotas on the subscribe route', function (): void {
    $mock = \Mockery::mock(QuotaServiceInterface::class);
    $mock->shouldReceive('checkQuota')
        ->once()
        ->with(\Mockery::on(fn ($app) => $app->id === $this->fixture['app_id']), 'realtime_connect')
        ->andReturn(['metric' => 'realtime', 'limit' => 1, 'current' => 1]);
    $mock->shouldReceive('checkStorageQuotaForUpload')->zeroOrMoreTimes()->andReturnNull();

    $this->app->instance(QuotaServiceInterface::class, $mock);

    $response = $this->postJson(
        "/api/apps/{$this->fixture['app_id']}/realtime/subscribe",
        ['collection' => 'posts'],
        [
            'X-Mozia-Api-Key' => $this->fixture['api_key'],
            'X-Connection-Id' => 'conn-1',
        ]
    );

    $response->assertStatus(429)
        ->assertJson([
            'code' => 'QUOTA_EXCEEDED',
            'metric' => 'realtime',
        ]);
});
