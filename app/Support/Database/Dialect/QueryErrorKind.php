<?php

namespace App\Support\Database\Dialect;

/**
 * Engine errors Core answers in its own words rather than as a 500.
 */
enum QueryErrorKind: string
{
    case StatementTimeout = 'statement_timeout';
    case InvalidRegex = 'invalid_regex';
    case Deadlock = 'deadlock';
    case LockWaitTimeout = 'lock_wait_timeout';
}
