<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\Pending;
use App\Support\Database\Dialect\Contracts\QueryErrorClassifier;
use App\Support\Database\Dialect\DialectFeatureNotImplemented;
use App\Support\Database\Dialect\QueryErrorKind;
use Illuminate\Database\QueryException;

/**
 * Pending: MySQL 3024 / ICU regex errors and MariaDB 1969 / 1139 are DB-5 (D3).
 */
class MySqlFamilyQueryErrorClassifier implements Pending, QueryErrorClassifier
{
    public function classify(QueryException $e): ?QueryErrorKind
    {
        throw DialectFeatureNotImplemented::for('QueryErrorClassifier', 'DB-5');
    }
}
