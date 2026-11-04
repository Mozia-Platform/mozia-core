<?php

namespace App\Exceptions\CloudCode;

use RuntimeException;

class CloudCodeDisabledException extends RuntimeException
{
    public const ERROR_CODE = 'CLOUD_CODE_DISABLED';

    public const MESSAGE = 'Cloud Code execution is disabled until an isolated runtime is available.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
