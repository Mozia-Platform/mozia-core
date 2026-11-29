<?php

use App\Support\Database\Dialect\Postgres\PostgresRequirements;
use App\Support\Database\Dialect\RequirementCheck;

/*
 * Stage 2 DB-3, PGC-7 / QA2-DB3-1: the PostgreSQL Unicode line judges what search uses today,
 * plain lower() under the database's default collation. ICU collations merely present on the
 * server do not make it OK.
 */

test('the Unicode line follows the database default collation, not the server ICU collations', function (string $provider, string $ctype, string $encoding, bool $icuAvailable, string $state, string $detail): void {
    $check = PostgresRequirements::unicodeFolding($provider, $ctype, $encoding, $icuAvailable);

    expect($check->capability)->toBe('database_unicode')
        ->and($check->state)->toBe($state)
        ->and($check->detail)->toContain($detail);
})->with([
    'libc C, ICU on the server (the QA case)' => ['c', 'C', 'UTF8', true, RequirementCheck::WARN, 'does not use them'],
    'libc POSIX, no ICU' => ['c', 'POSIX', 'UTF8', false, RequirementCheck::WARN, 'LC_CTYPE is POSIX'],
    'libc en_US.UTF-8' => ['c', 'en_US.UTF-8', 'UTF8', false, RequirementCheck::OK, 'folds Unicode letters'],
    'libc C.UTF-8' => ['c', 'C.UTF-8', 'UTF8', true, RequirementCheck::OK, 'folds Unicode letters'],
    'libc locale, LATIN1 encoding' => ['c', 'de_DE', 'LATIN1', false, RequirementCheck::WARN, 'encoding is LATIN1'],
    'ICU default collation, C ctype' => ['i', 'C', 'UTF8', false, RequirementCheck::OK, 'uses ICU'],
    'builtin provider (PostgreSQL 17)' => ['b', 'C.UTF-8', 'UTF8', true, RequirementCheck::WARN, 'builtin locale provider'],
]);
