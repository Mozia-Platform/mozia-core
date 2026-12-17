<?php

namespace App\Exceptions\LifecycleHooks;

/** The hook recursion depth limit was reached (a hook endpoint drove another write). Fail-closed. */
class LifecycleHookRecursionException extends LifecycleHookException
{
    public const ERROR_CODE = 'LIFECYCLE_HOOK_RECURSION';

    public const MESSAGE = 'Lifecycle hook recursion limit reached; the write was refused.';

    public const STATUS = 422;
}
