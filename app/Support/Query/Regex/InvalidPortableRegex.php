<?php

namespace App\Support\Query\Regex;

use InvalidArgumentException;

/**
 * A pattern outside the portable subset. The message completes "$regex for <field> ...",
 * so it reads as one sentence wherever it is reported.
 */
class InvalidPortableRegex extends InvalidArgumentException {}
