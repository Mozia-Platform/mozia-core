<?php

use Tests\TestCase;

uses(TestCase::class);

/*
 * Core 1.2.0 runs on PostgreSQL 16, MySQL 8.4 and MariaDB 10.11 / 11.4. The production image
 * must carry a PDO driver for each, and the MariaDB dump client; it must not offer a MariaDB
 * binary under a MySQL name, because mariadb-dump is not a supported client for MySQL 8.4.
 * MySQL 8.4 backups run with the official Oracle client on a host or in a sidecar (owner
 * decision on Q7), never inside this image.
 * The image build itself checks that the extensions load; this pins the Dockerfile text.
 */

it('builds pdo_mysql beside pdo_pgsql and checks that both load', function (): void {
    $dockerfile = file_get_contents(base_path('Dockerfile'));

    expect(preg_match('/docker-php-ext-install(.*?)&& apk del \.build-deps/s', $dockerfile, $m))->toBe(1)
        ->and($m[1])->toMatch('/^\s+pdo_pgsql \\\\$/m')
        ->and($m[1])->toMatch('/^\s+pdo_mysql \\\\$/m');

    expect($dockerfile)->toMatch('/for ext in [^;]*\bpdo_pgsql\b[^;]*\bpdo_mysql\b[^;]*; do/');
});

it('ships mariadb-dump and no MariaDB binary under a MySQL name', function (): void {
    $dockerfile = file_get_contents(base_path('Dockerfile'));

    expect($dockerfile)->toContain('apk add --no-cache mariadb-client')
        ->toContain('mariadb-dump --version')
        // The restore client's hardening flags exist in the image's client (QA2-DB12-14).
        ->toContain('for option in --binary-mode --sandbox; do')
        ->toContain('for path in /usr/bin/mysql*; do')
        ->toContain('for tool in mysqldump mysql; do')
        ->toContain('FAIL: $tool is still on PATH')
        ->not->toMatch('/apk add[^\n]*\bmysql-client\b/');
});

it('keeps PostgreSQL the default and puts each MySQL-family server behind its own profile', function (): void {
    foreach (['compose.yaml', 'docker-compose.integration.yml', 'docker-compose.staging.yml'] as $file) {
        $compose = file_get_contents(base_path($file));

        foreach (['mysql', 'mariadb', 'mariadb1011'] as $service) {
            expect(preg_match('/^( +)'.$service.':\n((?:\1 +.*\n|\n)*)/m', $compose, $m))->toBe(1, "{$file}: service {$service} not found")
                ->and($m[2])->toMatch('/profiles:\s*(\[\s*'.$service.'\s*\]|\n\s+- '.$service.'\n)/', "{$file}: {$service} must be opt-in by profile");
        }

        // The service itself, not a `postgres:` key under another service's depends_on: the
        // block that runs a postgres image.
        expect(preg_match('/^( +)(pgsql|postgres):\n((?:\1 +.*\n|\n)*)/m', preg_replace('/^( +)depends_on:\n(?:\1 +.*\n)*/m', '', $compose), $m))->toBe(1, "{$file}: no PostgreSQL service")
            ->and($m[3])->toMatch('/^ +image: .?postgres:16/m', "{$file}: the matched block is not the PostgreSQL service")
            ->and($m[3])->not->toContain('profiles:', "{$file}: PostgreSQL must start without a profile");
    }
});
