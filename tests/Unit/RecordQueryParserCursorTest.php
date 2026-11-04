<?php

use App\Support\Query\RecordQueryParser;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

it('accepts cursor pagination when ordered by createdAt', function (): void {
    $parser = app(RecordQueryParser::class);

    $query = $parser->fromRequest(new Request([
        'order' => '-createdAt',
        'cursor' => 'opaque-token',
        'cursorDirection' => 'after',
    ]));

    expect($query->cursor)->toBe('opaque-token')
        ->and($query->orders[0]['field'])->toBe('createdAt')
        ->and($query->cursorDirection)->toBe('after');
});

it('accepts cursor pagination when ordered by a custom field', function (): void {
    $parser = app(RecordQueryParser::class);

    $query = $parser->fromRequest(new Request([
        'order' => '-price',
        'cursor' => 'opaque-token',
    ]));

    expect($query->cursor)->toBe('opaque-token')
        ->and($query->orders[0]['field'])->toBe('price');
});

it('rejects cursor pagination with multiple explicit order fields', function (): void {
    $parser = app(RecordQueryParser::class);

    $this->expectException(ValidationException::class);
    $this->expectExceptionMessage('Cursor pagination currently supports a single explicit ordering field.');

    $parser->fromRequest(new Request([
        'order' => '-price,createdAt',
        'cursor' => 'opaque-token',
    ]));
});

it('rejects combining cursor pagination with skip pagination', function (): void {
    $parser = app(RecordQueryParser::class);

    $this->expectException(ValidationException::class);
    $this->expectExceptionMessage('Cursor pagination cannot be combined with skip or offset.');

    $parser->fromRequest(new Request([
        'cursor' => 'opaque-token',
        'skip' => 10,
    ]));
});
