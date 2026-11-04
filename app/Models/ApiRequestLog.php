<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Apps\app\Models\App;

class ApiRequestLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'app_id',
        'method',
        'endpoint',
        'status_code',
        'duration_ms',
        'request_headers',
        'request_body',
        'response_body',
        'ip_address',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'request_headers' => 'array',
            'request_body' => 'array',
            'response_body' => 'array',
            'duration_ms' => 'float',
            'created_at' => 'datetime',
        ];
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }
}
