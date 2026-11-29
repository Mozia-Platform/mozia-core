<?php

namespace App\Support\Database\MySql;

use Illuminate\Database\Schema\Grammars\MySqlGrammar;

/**
 * Laravel's MySQL schema grammar, with `timestamp` columns created as DATETIME (D6).
 */
class MySqlDateTimeSchemaGrammar extends MySqlGrammar
{
    use DateTimeSchemaGrammar;
}
