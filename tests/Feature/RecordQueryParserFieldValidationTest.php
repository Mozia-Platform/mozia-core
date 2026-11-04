<?php

use App\Support\Query\RecordQueryParser;
use Illuminate\Validation\ValidationException;

/*
|--------------------------------------------------------------------------
| RecordQueryParser::validateFieldName — SQL Injection Prevention
|--------------------------------------------------------------------------
*/

test('valid field names pass validation', function (string $field) {
    RecordQueryParser::validateFieldName($field);

    expect(true)->toBeTrue();
})->with([
    'simple' => ['price'],
    'underscore' => ['created_at'],
    'nested' => ['address.city'],
    'deep_nested' => ['user.profile.avatar'],
]);

test('invalid field names throw ValidationException', function (string $field) {
    RecordQueryParser::validateFieldName($field);
})->throws(ValidationException::class)->with([
    'sql_injection' => ["x' OR 1=1--"],
    'semicolon' => ['id; DROP TABLE records'],
    'empty' => [''],
    'space' => ['field name'],
]);
