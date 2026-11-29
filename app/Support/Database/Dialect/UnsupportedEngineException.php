<?php

namespace App\Support\Database\Dialect;

use RuntimeException;

/**
 * A security path was asked of an engine that has no SQL translation for it.
 *
 * Thrown instead of evaluating the rule in PHP over the match set: the request fails
 * closed rather than reading ACL metadata of records the caller cannot read.
 */
class UnsupportedEngineException extends RuntimeException
{
    public static function for(Engine $engine, string $feature): self
    {
        return new self("{$feature} is not available on {$engine->label()}.");
    }
}
