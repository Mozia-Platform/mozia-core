<?php

namespace App\Support\Database\MySql;

use Illuminate\Database\Schema\Grammars\MariaDbGrammar;

/**
 * Laravel's MariaDB schema grammar, with `timestamp` columns created as DATETIME (D6).
 */
class MariaDbDateTimeSchemaGrammar extends MariaDbGrammar
{
    use DateTimeSchemaGrammar;
}
