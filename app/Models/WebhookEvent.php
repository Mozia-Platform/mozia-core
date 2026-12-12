<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/**
 * A durable, transactional-outbox row: one domain event captured atomically with its mutation.
 * event_id is the stable ULID and the (app_id, event_id) idempotency key. The dispatcher fans an
 * undispatched row out to eligible subscriptions, then sets dispatched_at.
 *
 * @property string $event_id
 * @property int $app_id
 * @property string $type
 * @property string $resource_type
 * @property string $resource_id
 */
class WebhookEvent extends Model
{
    use HasFactory;

    protected $fillable = [
        'event_id', 'app_id', 'type', 'schema_version', 'resource_type', 'resource_id',
        'collection_id', 'occurred_at', 'payload', 'dispatched_at', 'claimed_at', 'claimed_by',
    ];

    protected function casts(): array
    {
        return [
            'schema_version' => 'integer',
            'occurred_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'claimed_at' => 'datetime',
            'payload' => 'array',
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

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'webhook_event_id');
    }
}
