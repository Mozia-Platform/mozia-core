<?php

namespace App\Support\Database\Dialect\MySql;

use App\Support\Database\Dialect\Contracts\JsonSql;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\SqlFragment;
use App\Support\Database\Dialect\UnsupportedEngineException;

/**
 * Record queries on a driver Core does not support (SQLite): refused, not approximated.
 *
 * The MySQL-family expressions are MySQL SQL since 1.2.0 (binary casts, LEFT, DECIMAL(65,30));
 * SQLite would run some of them with other meanings -- `CAST(x AS BINARY)` has NUMERIC
 * affinity there -- and give wrong answers without an error. Every expression throws
 * instead, so a record query on SQLite fails closed.
 */
class UnsupportedJsonSql implements JsonSql
{
    public function textPath(string $field): string
    {
        throw $this->refused();
    }

    public function jsonPath(string $field): string
    {
        throw $this->refused();
    }

    public function stringValue(string $field): string
    {
        throw $this->refused();
    }

    public function booleanValue(string $field): string
    {
        throw $this->refused();
    }

    public function numericValue(string $field): string
    {
        throw $this->refused();
    }

    public function isJsonNull(string $field): string
    {
        throw $this->refused();
    }

    public function keyMissing(string $field): string
    {
        throw $this->refused();
    }

    public function textIsNull(string $field): string
    {
        throw $this->refused();
    }

    public function textAsNumeric(string $field): string
    {
        throw $this->refused();
    }

    public function stringEquals(string $stringExpr, string $value): SqlFragment
    {
        throw $this->refused();
    }

    public function stringComparisonValue(string $field): string
    {
        throw $this->refused();
    }

    public function textSortKey(string $field): string
    {
        throw $this->refused();
    }

    public function numericOperand(): string
    {
        throw $this->refused();
    }

    public function textSortOperand(): string
    {
        throw $this->refused();
    }

    public function calendarDate(string $column): string
    {
        throw $this->refused();
    }

    protected function refused(): UnsupportedEngineException
    {
        return UnsupportedEngineException::for(Engine::Unsupported, 'Record querying');
    }
}
