<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\RecordShapeSql;

/**
 * JSON_TYPE reads MySQL's binary JSON and MariaDB's validated LONGTEXT alike.
 *
 * Its result is utf8mb4_bin while the literal takes the connection collation, which both
 * engines refuse to compare (probe run 173, C1); the type name is compared as bytes
 * (contract 4.12, form B).
 */
class MySqlFamilyRecordShapeSql implements RecordShapeSql
{
    public function topLevelIsList(string $data): string
    {
        return "CAST(JSON_TYPE({$data}) AS BINARY) = 'ARRAY'";
    }
}
