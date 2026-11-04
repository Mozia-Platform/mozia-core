<?php

namespace App\Services\CloudCode;

use App\Exceptions\CloudCode\CloudCodeDisabledException;
use App\Models\CloudFunction;
use App\Support\AppContext;

/**
 * Fail-closed boundary retained for callers while tenant execution is disabled.
 */
class CloudFunctionRunner
{
    /**
     * @param  array<string, mixed>  $params
     * @return array{success: false, error: string, code: string}
     */
    public function execute(CloudFunction $function, array $params = [], ?AppContext $context = null): array
    {
        return [
            'success' => false,
            'error' => CloudCodeDisabledException::MESSAGE,
            'code' => CloudCodeDisabledException::ERROR_CODE,
        ];
    }
}
