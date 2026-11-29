<?php

namespace App\Support\Database\Dialect\Contracts;

/**
 * Marks a dialect concern whose implementation for this engine has not landed yet.
 *
 * Capabilities reads it, so an engine never reports a security path as SQL before the
 * translation exists. The task that implements the concern removes the marker.
 */
interface Pending {}
