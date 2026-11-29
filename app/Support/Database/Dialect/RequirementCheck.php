<?php

namespace App\Support\Database\Dialect;

/**
 * One line of deployment-check output about the database server.
 */
final class RequirementCheck
{
    public const OK = 'OK';

    public const INFO = 'INFO';

    public const WARN = 'WARN';

    public const FAIL = 'FAIL';

    public function __construct(
        public readonly string $capability,
        public readonly string $state,
        public readonly string $detail,
    ) {}
}
