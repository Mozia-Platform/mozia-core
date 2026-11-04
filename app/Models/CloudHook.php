<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

class CloudHook extends Model
{
    use HasFactory;

    protected $fillable = [
        'app_id',
        'collection_id',
        'event_type',
        'function_name',
        'active',
    ];

    public const EVENT_BEFORE_SAVE = 'beforeSave';

    public const EVENT_AFTER_SAVE = 'afterSave';

    public const EVENT_BEFORE_DELETE = 'beforeDelete';

    public const EVENT_AFTER_DELETE = 'afterDelete';

    public const VALID_EVENTS = [
        self::EVENT_BEFORE_SAVE,
        self::EVENT_AFTER_SAVE,
        self::EVENT_BEFORE_DELETE,
        self::EVENT_AFTER_DELETE,
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    public function scopeActive($query)
    {
        return $query->where('active', true);
    }
}
