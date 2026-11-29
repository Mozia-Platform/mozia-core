<?php

namespace App\Support\Database\Dialect\Contracts;

/**
 * Record JSON shapes in storage (contract 4.11; owner DB-21).
 */
interface RecordShapeSql
{
    /**
     * True when the document in $data (a qualified, wrapped column) is a JSON array at its
     * top level: record `data` written before 1.2.0 that G1 now stores as an object.
     */
    public function topLevelIsList(string $data): string;
}
