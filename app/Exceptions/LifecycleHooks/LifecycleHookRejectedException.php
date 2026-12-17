<?php

namespace App\Exceptions\LifecycleHooks;

/** An active before-hook explicitly rejected the write (decision: reject). */
class LifecycleHookRejectedException extends LifecycleHookException
{
    public const ERROR_CODE = 'LIFECYCLE_HOOK_REJECTED';

    public const MESSAGE = 'The write was rejected by a lifecycle hook.';

    public const STATUS = 422;
}
