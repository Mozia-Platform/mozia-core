<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Apps\app\Models\App;

class CloudFunction extends Model
{
    use HasFactory;

    protected $fillable = [
        'app_id',
        'name',
        'runtime',
        'code',
        'active',
        'timeout',
        'memory_limit',
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'timeout' => 'integer',
            'memory_limit' => 'integer',
        ];
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    public function scopeActive($query)
    {
        return $query->where('active', true);
    }
}
