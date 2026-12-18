<?php

namespace App\Exceptions\LifecycleHooks;

/**
 * The record changed between the point a before-update hook observed it and the commit. Fail-closed
 * concurrency protection: the write is refused so a hook decision is never applied to a record it did
 * not see. The client should re-read and retry.
 */
class LifecycleStaleRecordException extends LifecycleHookException
{
    public const ERROR_CODE = 'LIFECYCLE_STALE_RECORD';

    public const MESSAGE = 'The record changed during hook evaluation; retry the write.';

    public const STATUS = 409;
}
