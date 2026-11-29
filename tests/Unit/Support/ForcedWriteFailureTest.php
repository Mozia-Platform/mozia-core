<?php

use Illuminate\Database\QueryException;
use Tests\Support\ForcedWriteFailure;

/*
| The MySQL-family stand-in for a trigger's SIGNAL carries the identity a real one has, so
| code that classifies a QueryException by SQLSTATE or driver error number treats both alike.
*/

test('the forced failure looks like a trigger SIGNAL: SQLSTATE 45000, error 1644', function () {
    $signal = ForcedWriteFailure::signal('lm04: forced failure');
    $query = new QueryException('mysql', 'delete from `t`', [], $signal);

    expect($signal->getCode())->toBe('45000')
        ->and($signal->errorInfo)->toBe(['45000', 1644, 'lm04: forced failure'])
        ->and($query->getCode())->toBe('45000')
        ->and($query->errorInfo)->toBe(['45000', 1644, 'lm04: forced failure']);
});
