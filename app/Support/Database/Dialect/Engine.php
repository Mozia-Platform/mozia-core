<?php

namespace App\Support\Database\Dialect;

/**
 * The database engines Core knows by name.
 *
 * Postgres, MySql and MariaDb are the engines Core 1.2 supports. Unsupported is every
 * other driver -- SQLite in unit tests -- which keeps the SQL it was given before 1.2
 * and is refused for production use by deployment-check.
 */
enum Engine: string
{
    case Postgres = 'pgsql';
    case MySql = 'mysql';
    case MariaDb = 'mariadb';
    case Unsupported = 'unsupported';

    public function isMySqlFamily(): bool
    {
        return $this === self::MySql || $this === self::MariaDb;
    }

    public function isSupported(): bool
    {
        return $this !== self::Unsupported;
    }

    public function label(): string
    {
        return match ($this) {
            self::Postgres => 'PostgreSQL',
            self::MySql => 'MySQL',
            self::MariaDb => 'MariaDB',
            self::Unsupported => 'Unsupported engine',
        };
    }
}
