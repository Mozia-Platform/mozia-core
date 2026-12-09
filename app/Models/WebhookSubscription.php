<?php

namespace App\Models;

use App\Casts\EncryptedPluginConfig;
use App\Enums\WebhookEventType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/**
 * An application-scoped webhook subscription. The signing secret is encrypted at rest and hidden
 * from every array/JSON serialization; it is revealed exactly once, at creation and rotation,
 * through the management API/Dashboard — never from a read. Use safeMetadata() for any exposure.
 *
 * @property int $id
 * @property int $app_id
 * @property array<int,string> $events
 * @property bool $enabled
 * @property int $secret_version
 */
class WebhookSubscription extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'app_id', 'name', 'url', 'events', 'collection_id', 'enabled',
        'signing_secret', 'secret_version', 'created_by_type', 'created_by_id',
    ];

    /** The signing secret never appears in array/JSON output. */
    protected $hidden = ['signing_secret'];

    protected function casts(): array
    {
        return [
            'events' => 'array',
            'enabled' => 'boolean',
            'signing_secret' => EncryptedPluginConfig::class,
            'secret_version' => 'integer',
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
        return $this->hasMany(WebhookDelivery::class, 'subscription_id');
    }

    /**
     * Whether this subscription should receive a given event. Record events honour the optional
     * collection scope; a null collection_id means all collections in the app.
     */
    public function subscribesTo(WebhookEventType|string $type, ?int $collectionId): bool
    {
        if (! $this->enabled || $this->trashed()) {
            return false;
        }

        $typeValue = $type instanceof WebhookEventType ? $type->value : $type;

        if (! in_array($typeValue, (array) $this->events, true)) {
            return false;
        }

        return $this->collection_id === null || $this->collection_id === $collectionId;
    }

    /**
     * The only safe public projection of a subscription: no signing secret, ever.
     *
     * @return array<string,mixed>
     */
    public function safeMetadata(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'url' => $this->url,
            'events' => array_values((array) $this->events),
            'collection_id' => $this->collection_id,
            'enabled' => (bool) $this->enabled,
            'secret_version' => (int) $this->secret_version,
            'created_at' => optional($this->created_at)->toISOString(),
            'updated_at' => optional($this->updated_at)->toISOString(),
        ];
    }
}
