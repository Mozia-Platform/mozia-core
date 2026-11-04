<?php

namespace Modules\Analytics\app\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Apps\app\Models\App;

class Analytic extends Model
{
    use HasFactory;

    protected $table = 'analytics';

    protected $fillable = [
        'app_id',
        'event',
        'payload',
    ];

    /**
     * Get the factory for the model.
     */
    protected static function newFactory(): \Modules\Analytics\database\factories\AnalyticFactory
    {
        return \Modules\Analytics\database\factories\AnalyticFactory::new();
    }

    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }

    /**
     * Get the app this analytic event belongs to.
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }
}
