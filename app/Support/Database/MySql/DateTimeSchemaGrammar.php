<?php

namespace App\Support\Database\MySql;

use Illuminate\Support\Fluent;

/**
 * D6 (Core 1.2.0): on MySQL and MariaDB every `timestamp()` column is a DATETIME.
 *
 * A MySQL-family TIMESTAMP ends on 2038-01-19 and is converted through the session
 * `time_zone` on every read and write. DATETIME has neither limit nor conversion. Core
 * stores UTC throughout (`app.timezone` is UTC, and the connection's `timezone` option sets
 * the session to `+00:00`, contract 4.7), so a DATETIME holds exactly the value written.
 *
 * Mapped in the schema grammar, so every `timestamp()`, `timestampTz()`, `timestamps()`
 * and `softDeletes()` column -- in the existing migrations and in future ones -- is created
 * as DATETIME, with its precision. `useCurrent()` and `useCurrentOnUpdate()` keep working:
 * DATETIME accepts `DEFAULT CURRENT_TIMESTAMP` and `ON UPDATE CURRENT_TIMESTAMP`.
 *
 * This applies to tables created from now on. MySQL-family support is for fresh installs
 * only (coordinator ruling Q8); an existing table is not rebuilt.
 */
trait DateTimeSchemaGrammar
{
    /**
     * @param  Fluent<string, mixed>  $column
     */
    protected function typeTimestamp(Fluent $column)
    {
        return $this->typeDateTime($column);
    }

    /**
     * @param  Fluent<string, mixed>  $column
     */
    protected function typeTimestampTz(Fluent $column)
    {
        return $this->typeDateTime($column);
    }
}
