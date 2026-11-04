<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Apps\app\Models\App;

class RecordVersion extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'record_id',
        'collection_id',
        'app_id',
        'data',
        'operation',
        'actor_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }
}
