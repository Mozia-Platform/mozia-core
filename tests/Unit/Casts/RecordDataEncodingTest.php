<?php

use App\Casts\RecordData;
use Modules\Records\app\Models\Record;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Probe run 175, part B: record data is written with non-ASCII characters and `/` as
 * themselves, so MariaDB (which keeps the text as written) stores no \u or \/ escapes.
 * The decoded value, and the number rendering (G5), are what they were.
 */
test('record data is written without unicode or slash escapes, numbers as before', function () {
    $cast = new RecordData;
    $data = ['Élan' => 'été/ΑΒΓ', 'ключ' => ['😀', 'a/b'], 'n' => 100.0, 'z' => -0.0, 'big' => 1.0e25, 'q' => 'say "hi" \\ ok'];

    $stored = $cast->set(new Record, 'data', $data, []);

    expect($stored)->toContain('"Élan":"été/ΑΒΓ"')
        ->and($stored)->toContain('"ключ":["😀","a/b"]')
        ->and($stored)->toContain('"n":100,')
        ->and($stored)->not->toMatch('/\\\\u[0-9a-fA-F]{4}/')
        ->and($stored)->not->toContain('\/')
        ->and($cast->get(new Record, 'data', $stored, []))->toBe(json_decode(json_encode($data), true))
        ->and(RecordData::ENCODE_FLAGS)->toBe(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
});
