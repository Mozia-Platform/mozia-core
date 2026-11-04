<?php

use App\Support\Query\RecordQueryParser;
use Illuminate\Http\Request;

test('parses $or with simple conditions', function () {
    $request = Request::create('/', 'GET', [
        'where' => json_encode([
            '$or' => [
                ['status' => 'active'],
                ['views' => ['$gt' => 100]],
            ],
        ]),
    ]);

    $parser = app(RecordQueryParser::class);
    $dto = $parser->fromRequest($request);

    expect($dto->conditions)->toHaveCount(1);
    expect($dto->conditions[0])->toHaveKey('logic', 'or');
    expect($dto->conditions[0]['conditions'])->toHaveCount(2);
    expect($dto->conditions[0]['conditions'][0])->toMatchArray([
        'field' => 'status',
        'operator' => \App\Support\Query\Operators::Eq,
        'value' => 'active',
    ]);
    expect($dto->conditions[0]['conditions'][1])->toMatchArray([
        'field' => 'views',
        'operator' => \App\Support\Query\Operators::Gt,
        'value' => 100,
    ]);
});

test('parses $and with simple conditions', function () {
    $request = Request::create('/', 'GET', [
        'where' => json_encode([
            '$and' => [
                ['category' => 'tech'],
                ['published' => true],
            ],
        ]),
    ]);

    $parser = app(RecordQueryParser::class);
    $dto = $parser->fromRequest($request);

    expect($dto->conditions)->toHaveCount(2);
    expect($dto->conditions[0])->toMatchArray([
        'field' => 'category',
        'operator' => \App\Support\Query\Operators::Eq,
        'value' => 'tech',
    ]);
    expect($dto->conditions[1])->toMatchArray([
        'field' => 'published',
        'operator' => \App\Support\Query\Operators::Eq,
        'value' => true,
    ]);
});

test('parses nested fields with dot notation', function () {
    $request = Request::create('/', 'GET', [
        'where' => json_encode([
            'author.name' => 'John',
            'address.city' => ['$eq' => 'Cairo'],
        ]),
    ]);

    $parser = app(RecordQueryParser::class);
    $dto = $parser->fromRequest($request);

    expect($dto->conditions)->toHaveCount(2);
    expect($dto->conditions[0])->toMatchArray([
        'field' => 'author.name',
        'operator' => \App\Support\Query\Operators::Eq,
        'value' => 'John',
    ]);
    expect($dto->conditions[1])->toMatchArray([
        'field' => 'address.city',
        'operator' => \App\Support\Query\Operators::Eq,
        'value' => 'Cairo',
    ]);
});

test('parses includeTotal=false', function () {
    $request = Request::create('/', 'GET', [
        'includeTotal' => 'false',
    ]);

    $parser = app(RecordQueryParser::class);
    $dto = $parser->fromRequest($request);

    expect($dto->includeTotal)->toBeFalse();
});

test('parses include_total=false as a legacy alias', function () {
    $request = Request::create('/', 'GET', [
        'include_total' => 'false',
    ]);

    $parser = app(RecordQueryParser::class);
    $dto = $parser->fromRequest($request);

    expect($dto->includeTotal)->toBeFalse();
});

test('parses includeTotal=true by default', function () {
    $request = Request::create('/', 'GET', []);

    $parser = app(RecordQueryParser::class);
    $dto = $parser->fromRequest($request);

    expect($dto->includeTotal)->toBeTrue();
});

test('parses camelCase cursorDirection with cursor pagination', function () {
    $request = Request::create('/', 'GET', [
        'cursor' => 'opaque-token',
        'cursorDirection' => 'before',
    ]);

    $parser = app(RecordQueryParser::class);
    $dto = $parser->fromRequest($request);

    expect($dto->cursorDirection)->toBe('before');
});
