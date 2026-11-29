<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\QueryErrorClassifier;
use App\Support\Database\Dialect\QueryErrorKind;
use Illuminate\Database\QueryException;

/**
 * By SQLSTATE, which is what QueryException::getCode() carries for PDO errors.
 */
class PostgresQueryErrorClassifier implements QueryErrorClassifier
{
    public function classify(QueryException $e): ?QueryErrorKind
    {
        return match ((string) $e->getCode()) {
            '57014' => QueryErrorKind::StatementTimeout,
            '2201B' => QueryErrorKind::InvalidRegex,
            '40P01' => QueryErrorKind::Deadlock,
            '55P03' => QueryErrorKind::LockWaitTimeout,
            default => null,
        };
    }
}
