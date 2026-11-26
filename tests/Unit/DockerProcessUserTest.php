<?php

use Tests\TestCase;

uses(TestCase::class);

/*
 * The queue workers and the scheduler ran as root inside the image. The first one to log
 * created storage/logs/laravel.log as 0644 root:root, after which every web request
 * (php-fpm, www-data) that had to log answered a bare 500: "could not be opened in append
 * mode". Every process that runs artisan in the background must run as www-data.
 */

/** @return array<string, array<string, string>> section => key => value */
function supervisorSections(): array
{
    $sections = [];
    $current = null;

    foreach (file(base_path('docker/supervisor.conf'), FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim($line);

        if ($line === '' || str_starts_with($line, ';')) {
            continue;
        }

        if (preg_match('/^\[(.+)\]$/', $line, $m)) {
            $current = $m[1];
            $sections[$current] = [];

            continue;
        }

        [$key, $value] = array_map('trim', explode('=', $line, 2));
        $sections[$current][$key] = $value;
    }

    return $sections;
}

it('runs the supervisor queue workers and scheduler as www-data', function (): void {
    $sections = supervisorSections();

    foreach (['queue-default', 'queue-realtime', 'scheduler'] as $program) {
        expect($sections)->toHaveKey("program:{$program}")
            ->and($sections["program:{$program}"]['user'] ?? null)->toBe('www-data', "{$program} must not run as root");
    }

    // Every program that runs artisan is covered, including any added later.
    foreach ($sections as $name => $options) {
        if (str_contains($options['command'] ?? '', 'artisan')) {
            expect($options['user'] ?? null)->toBe('www-data', "{$name} runs artisan as root");
        }
    }
});

it('runs the staging queue workers and scheduler as www-data', function (): void {
    $compose = file_get_contents(base_path('docker-compose.staging.yml'));

    foreach (['worker-default', 'worker-realtime', 'scheduler'] as $service) {
        expect(preg_match('/^  '.preg_quote($service, '/').':\n((?:    .*\n|\n)*)/m', $compose, $m))->toBe(1, "service {$service} not found")
            ->and($m[1])->toMatch('/^    user: www-data$/m', "{$service} must not run as root");
    }
});
