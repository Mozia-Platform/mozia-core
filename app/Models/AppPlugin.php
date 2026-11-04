<?php

namespace App\Models;

use App\Casts\EncryptedPluginConfig;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Apps\app\Models\App;

class AppPlugin extends Model
{
    protected $hidden = [
        'config',
    ];

    protected $fillable = [
        'app_id',
        'plugin_id',
        'config',
        'enabled',
    ];

    protected function casts(): array
    {
        return [
            'config' => EncryptedPluginConfig::class,
            'enabled' => 'boolean',
        ];
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }
}
