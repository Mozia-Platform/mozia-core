<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Apps\app\Models\App;

/**
 * A persisted push notification request (Push-04). The row is committed first; delivery jobs are
 * dispatched only after the surrounding transaction commits.
 *
 * @property int $app_id
 * @property array<string, mixed>|null $data
 * @property array<string, mixed> $target
 */
class Notification extends Model
{
    protected $fillable = [
        'app_id', 'created_by_type', 'created_by_id', 'title', 'body',
        'data', 'target', 'status', 'scheduled_at', 'idempotency_key',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'target' => 'array',
            'scheduled_at' => 'datetime',
        ];
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(NotificationDelivery::class);
    }
}
