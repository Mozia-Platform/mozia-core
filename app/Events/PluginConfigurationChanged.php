<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PluginConfigurationChanged
{
    use Dispatchable, SerializesModels;

    /**
     * @param  array<int, string>  $changedFields
     * @param  array<int, string>  $removedSecretFields
     */
    public function __construct(
        public readonly int $appId,
        public readonly string $pluginId,
        public readonly string $action,
        public readonly array $changedFields = [],
        public readonly array $removedSecretFields = [],
    ) {}
}
