<?php

use App\Realtime\RealtimeQueryMatcher;
use App\Support\Query\Operators;
use App\Support\Query\QueryDTO;
use Modules\Records\app\Models\Record;

beforeEach(function () {
    $this->matcher = app(RealtimeQueryMatcher::class);
});

test('matches $or when any condition is true', function () {
    $record = new Record([
        'data' => ['status' => 'active', 'views' => 50],
    ]);

    $query = new QueryDTO(conditions: [
        [
            'logic' => 'or',
            'conditions' => [
                ['field' => 'status', 'operator' => Operators::Eq, 'value' => 'active'],
                ['field' => 'views', 'operator' => Operators::Gt, 'value' => 100],
            ],
        ],
    ]);

    expect($this->matcher->matches($record, $query))->toBeTrue();
});

test('does not match $or when no condition is true', function () {
    $record = new Record([
        'data' => ['status' => 'draft', 'views' => 50],
    ]);

    $query = new QueryDTO(conditions: [
        [
            'logic' => 'or',
            'conditions' => [
                ['field' => 'status', 'operator' => Operators::Eq, 'value' => 'active'],
                ['field' => 'views', 'operator' => Operators::Gt, 'value' => 100],
            ],
        ],
    ]);

    expect($this->matcher->matches($record, $query))->toBeFalse();
});

test('matches $and when all conditions are true', function () {
    $record = new Record([
        'data' => ['category' => 'tech', 'published' => true],
    ]);

    $query = new QueryDTO(conditions: [
        ['field' => 'category', 'operator' => Operators::Eq, 'value' => 'tech'],
        ['field' => 'published', 'operator' => Operators::Eq, 'value' => true],
    ]);

    expect($this->matcher->matches($record, $query))->toBeTrue();
});

test('matches nested field with dot notation', function () {
    $record = new Record([
        'data' => [
            'author' => ['name' => 'John', 'email' => 'john@example.com'],
            'address' => ['city' => 'Cairo'],
        ],
    ]);

    $query = new QueryDTO(conditions: [
        ['field' => 'author.name', 'operator' => Operators::Eq, 'value' => 'John'],
        ['field' => 'address.city', 'operator' => Operators::Eq, 'value' => 'Cairo'],
    ]);

    expect($this->matcher->matches($record, $query))->toBeTrue();
});

test('does not match when nested field is missing', function () {
    $record = new Record([
        'data' => ['author' => ['email' => 'john@example.com']],
    ]);

    $query = new QueryDTO(conditions: [
        ['field' => 'author.name', 'operator' => Operators::Eq, 'value' => 'John'],
    ]);

    expect($this->matcher->matches($record, $query))->toBeFalse();
});
