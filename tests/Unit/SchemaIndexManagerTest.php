<?php

use App\Support\Database\SchemaIndexManager;

/*
| Field index names (R2-F1, R2-F1b). Tags between the collection id and the first `_`
| ("t" text index, "h" hashed field name) keep the kinds apart; a field name that is not its
| own slug, or a name over 63 bytes, gets a hash of the exact field name, so no two fields
| share a name and PostgreSQL stores the name exactly as computed.
*/

function simHash(string $field): string
{
    return substr(hash('sha256', $field), 0, 10);
}

test('schema index manager creates nested field index names safely', function () {
    $manager = app(SchemaIndexManager::class);

    // A dotted name is not its own slug: hashed, so it cannot meet a field named author_name.
    expect($manager->indexName(5, 'author.name'))->toBe('idx_records_c5h_author_name_'.simHash('author.name'))
        ->and($manager->indexName(5, 'address.city'))->toBe('idx_records_c5h_address_city_'.simHash('address.city'))
        ->and($manager->indexName(5, 'author_name'))->toBe('idx_records_c5_author_name');
});

test('schema index manager builds nested json path expressions', function () {
    $manager = app(SchemaIndexManager::class);
    $method = new ReflectionMethod($manager, 'indexExpression');
    $method->setAccessible(true);

    $expression = $method->invoke($manager, 'author.name', 'string');

    expect($expression)->toContain("data->'author'->>'name'")
        ->and($expression)->not->toContain("data->>'author.name'");
});

test('no two fields or kinds of index share a name', function () {
    $manager = app(SchemaIndexManager::class);
    $long = str_repeat('a', 70);

    $names = [
        $manager->indexName(1, 'x', 'string'),
        $manager->indexName(1, 'x_c', 'number'),
        $manager->indexName(1, 'x', 'number'),
        $manager->indexName(1, 't_x', 'number'),
        $manager->indexName(1, 'a.b', 'number'),
        $manager->indexName(1, 'a_b', 'number'),
        $manager->indexName(1, 'Name', 'number'),
        $manager->indexName(1, 'name', 'number'),
        $manager->indexName(1, $long.'1', 'string'),
        $manager->indexName(1, $long.'2', 'string'),
        $manager->indexName(12, 'x', 'number'),
        $manager->indexName(12, 'x', 'string'),
    ];

    expect(array_unique($names))->toHaveCount(count($names))
        // Text `x` and numeric `x_c` collided under the 1.2.0 draft's `_c` suffix.
        ->and($manager->indexName(1, 'x', 'string'))->toBe('idx_records_c1t_x')
        ->and($manager->indexName(1, 'x_c', 'number'))->toBe('idx_records_c1_x_c');
});

test('every name fits in 63 bytes, lower case, and is the same every time', function () {
    $manager = app(SchemaIndexManager::class);

    foreach ([str_repeat('a', 70), str_repeat('Ab.', 40), 'Name', 'é_field', 'x'] as $field) {
        foreach (['string', 'number', null] as $type) {
            $name = $manager->indexName(9_223_372_036_854_775_807, $field, $type);

            expect(strlen($name))->toBeLessThanOrEqual(63)
                ->and($name)->toBe(strtolower($name))
                ->and($name)->toMatch('/^[a-z0-9_]+$/')
                ->and($manager->indexName(9_223_372_036_854_775_807, $field, $type))->toBe($name);
        }
    }

    expect($manager->indexName(3, str_repeat('a', 70), 'string'))
        ->toBe('idx_records_c3th_'.str_repeat('a', 63 - strlen('idx_records_c3th_') - 11).'_'.simHash(str_repeat('a', 70)));
});

test('a collection owns only its own indexes: collection 1 does not claim collection 12s (R2-F1)', function () {
    $manager = app(SchemaIndexManager::class);
    $own = new ReflectionMethod($manager, 'ownIndexNames');

    $names = [
        'idx_records_c1_n',
        'idx_records_c1t_title',
        'idx_records_c1h_author_name_0123456789',
        'idx_records_c1th_author_name_0123456789',
        'idx_records_c12_n',
        'idx_records_c12t_title',
        'idx_records_c12h_x_0123456789',
        'idx_records_c1x_n',
        'idx_records_c10_n',
        'idx_records_data_gin',
        'records_app_id_collection_id_index',
    ];

    expect(array_keys($own->invoke($manager, 1, $names)))->toBe([
        'idx_records_c1_n',
        'idx_records_c1t_title',
        'idx_records_c1h_author_name_0123456789',
        'idx_records_c1th_author_name_0123456789',
    ])
        ->and(array_keys($own->invoke($manager, 12, $names)))->toBe([
            'idx_records_c12_n',
            'idx_records_c12t_title',
            'idx_records_c12h_x_0123456789',
        ]);
});
