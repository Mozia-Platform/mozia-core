<?php

namespace App\Support\Database\Dialect\Contracts;

use Illuminate\Database\Eloquent\Builder;

/**
 * Row locks Laravel's builder cannot express portably.
 */
interface LockingSql
{
    /**
     * Lock FOR UPDATE every row $query matches, in id order, without loading the ids into
     * PHP, and return how many there are.
     */
    public function lockForUpdateCount(Builder $query): int;
}
