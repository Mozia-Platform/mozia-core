<?php

namespace App\Support\Database\Dialect;

use LogicException;

/**
 * A dialect concern whose implementation has not landed yet (Stage 2 task in progress).
 * Reaching one is a programming error: callers check Capabilities first.
 */
class DialectFeatureNotImplemented extends LogicException
{
    public static function for(string $concern, string $task): self
    {
        return new self("{$concern} is not implemented for this engine yet ({$task}).");
    }
}
