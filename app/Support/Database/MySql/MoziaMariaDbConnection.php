<?php

namespace App\Support\Database\MySql;

use Illuminate\Database\MariaDbConnection;

/**
 * The `mariadb` driver's connection, with Core's schema grammar (D6: `timestamp` columns are
 * DATETIME). Registered for the driver in AppServiceProvider through
 * Connection::resolverFor(). Everything else is Laravel's MariaDbConnection.
 */
class MoziaMariaDbConnection extends MariaDbConnection
{
    /**
     * @return MariaDbDateTimeSchemaGrammar
     */
    protected function getDefaultSchemaGrammar()
    {
        return new MariaDbDateTimeSchemaGrammar($this);
    }
}
