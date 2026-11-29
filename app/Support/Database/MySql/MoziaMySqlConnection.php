<?php

namespace App\Support\Database\MySql;

use Illuminate\Database\MySqlConnection;

/**
 * The `mysql` driver's connection, with Core's schema grammar (D6: `timestamp` columns are
 * DATETIME). Registered for the driver in AppServiceProvider through
 * Connection::resolverFor(). Everything else is Laravel's MySqlConnection, so a MariaDB
 * server reached through the `mysql` driver behaves as it did.
 */
class MoziaMySqlConnection extends MySqlConnection
{
    /**
     * @return MySqlDateTimeSchemaGrammar
     */
    protected function getDefaultSchemaGrammar()
    {
        return new MySqlDateTimeSchemaGrammar($this);
    }
}
