<?php

namespace App\Support\Database\Dialect\Contracts;

use App\Support\Database\Dialect\RequirementCheck;

/**
 * Server checks for deployment-check: supported version, session settings Core relies
 * on (collation, isolation, time zone, strictness) and capability notes (D5, D7).
 */
interface EngineRequirements
{
    /** @return array<int, RequirementCheck> */
    public function checks(): array;
}
