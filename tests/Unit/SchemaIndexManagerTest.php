<?php

use App\Support\Database\SchemaIndexManager;

test('schema index manager creates nested field index names safely', function () {
    $manager = app(SchemaIndexManager::class);

    expect($manager->indexName(5, 'author.name'))->toBe('idx_records_c5_author_name')
        ->and($manager->indexName(5, 'address.city'))->toBe('idx_records_c5_address_city');
});

test('schema index manager builds nested json path expressions', function () {
    $manager = app(SchemaIndexManager::class);
    $method = new ReflectionMethod($manager, 'indexExpression');
    $method->setAccessible(true);

    $expression = $method->invoke($manager, 'author.name', 'string');

    expect($expression)->toContain("data->'author'->>'name'")
        ->and($expression)->not->toContain("data->>'author.name'");
});
