<?php

namespace App\Support\Database\Dialect;

/**
 * A piece of SQL and the bindings its placeholders take, in order.
 */
final class SqlFragment
{
    /**
     * @param  array<int, mixed>  $bindings
     */
    public function __construct(
        public readonly string $sql,
        public readonly array $bindings = [],
    ) {}
}
