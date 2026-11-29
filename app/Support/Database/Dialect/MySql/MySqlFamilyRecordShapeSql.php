<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\RecordShapeSql;

/**
 * JSON_TYPE reads MySQL's binary JSON and MariaDB's validated LONGTEXT alike.
 */
class MySqlFamilyRecordShapeSql implements RecordShapeSql
{
    public function topLevelIsList(string $data): string
    {
        return "JSON_TYPE({$data}) = 'ARRAY'";
    }
}
