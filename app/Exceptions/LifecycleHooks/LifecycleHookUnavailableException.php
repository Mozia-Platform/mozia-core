<?php

namespace App\Exceptions\LifecycleHooks;

/**
 * An active before-hook could not be satisfied (endpoint unavailable, timeout, non-200, unparseable
 * or oversized response). Fail-closed: the write is refused rather than committed without the hook.
 */
class LifecycleHookUnavailableException extends LifecycleHookException
{
    public const ERROR_CODE = 'LIFECYCLE_HOOK_UNAVAILABLE';

    public const MESSAGE = 'A required lifecycle hook is unavailable; the write was refused.';

    public const STATUS = 422;
}
