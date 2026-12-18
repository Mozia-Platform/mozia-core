<?php

namespace App\Exceptions\LifecycleHooks;

use RuntimeException;

/**
 * Base for lifecycle-hook write failures. Each subclass carries a stable ERROR_CODE and HTTP STATUS;
 * bootstrap/app.php renders them to the uniform {success,message,code} API envelope. The optional
 * reason is a short, hook-supplied, non-sensitive string surfaced to the caller (rejections only).
 */
abstract class LifecycleHookException extends RuntimeException
{
    public function __construct(public readonly ?string $reason = null, ?string $message = null)
    {
        parent::__construct($message ?? static::MESSAGE);
    }

    public const ERROR_CODE = 'LIFECYCLE_HOOK_ERROR';

    public const MESSAGE = 'A lifecycle hook prevented this write.';

    public const STATUS = 422;
}
