<?php

namespace App\Support\Database\Dialect\Postgres;

use App\Support\Database\Dialect\Contracts\RecordShapeSql;

class PostgresRecordShapeSql implements RecordShapeSql
{
    public function topLevelIsList(string $data): string
    {
        return "jsonb_typeof({$data}) = 'array'";
    }
}
