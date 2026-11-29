<?php

namespace App\Support\Database\Dialect\Contracts;

use App\Support\Database\Dialect\QueryErrorKind;
use Illuminate\Database\QueryException;

/**
 * Engine error codes, mapped to the kinds Core answers itself.
 */
interface QueryErrorClassifier
{
    /** The kind of $e, or null when Core has no answer of its own for it. */
    public function classify(QueryException $e): ?QueryErrorKind;
}
