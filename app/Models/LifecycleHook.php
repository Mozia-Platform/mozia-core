<?php

namespace App\Models;

use App\Casts\EncryptedPluginConfig;
use App\Enums\LifecycleHookEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/**
 * An application-scoped lifecycle hook (Core 1.5.0). Targets an external HTTPS endpoint. The signing
 * secret is encrypted at rest and hidden from every serialization; it is revealed exactly once, at
 * creation and rotate-secret, through the management API/Dashboard — never from a read. Use
 * safeMetadata() for any exposure.
 *
 * @property int $id
 * @property int $app_id
 * @property int|null $collection_id
 * @property string $event
 * @property string $phase
 * @property bool $active
 * @property int $priority
 * @property bool $transform_allowed
 */
class LifecycleHook extends Model
{
    use HasFactory;

    protected $fillable = [
        'app_id', 'collection_id', 'event', 'phase', 'url', 'target_kind', 'target_function_id',
        'signing_secret', 'secret_version', 'active', 'priority', 'timeout_ms', 'transform_allowed',
        'description', 'created_by_type', 'created_by_id',
    ];

    /** A lifecycle hook that targets a URL (the default/original kind). */
    public const TARGET_URL = 'url';

    /** A lifecycle hook that targets a function (Core 1.6.0 M4; after-events only). */
    public const TARGET_FUNCTION = 'function';

    /** The signing secret never appears in array/JSON output. */
    protected $hidden = ['signing_secret'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'priority' => 'integer',
            'timeout_ms' => 'integer',
            'secret_version' => 'integer',
            'transform_allowed' => 'boolean',
            'target_function_id' => 'integer',
            'signing_secret' => EncryptedPluginConfig::class,
        ];
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    /** Whether this hook invokes a function (Core 1.6.0 M4) rather than delivering to a URL. */
    public function isFunctionTarget(): bool
    {
        return $this->target_kind === self::TARGET_FUNCTION && $this->target_function_id !== null;
    }

    public function functionTarget(): BelongsTo
    {
        return $this->belongsTo(MoziaFunction::class, 'target_function_id');
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    public function executions(): HasMany
    {
        return $this->hasMany(LifecycleHookExecution::class, 'hook_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(LifecycleHookDelivery::class, 'hook_id');
    }

    public function eventEnum(): LifecycleHookEvent
    {
        return LifecycleHookEvent::from($this->event);
    }

    /** The decrypted hex signing secret, read only where a request is signed. Never logged. */
    public function secretHex(): string
    {
        $config = $this->signing_secret;

        return is_array($config) ? (string) ($config['secret'] ?? '') : (string) $config;
    }

    /**
     * Active hooks for an app + one of the given events, honouring the optional per-collection scope
     * (null collection_id = all collections). Deterministically ordered: priority ASC, then id ASC.
     *
     * @param  list<string>  $events
     */
    public function scopeActiveFor(Builder $query, int $appId, ?int $collectionId, array $events): Builder
    {
        return $query
            ->where('app_id', $appId)
            ->where('active', true)
            ->whereIn('event', $events)
            ->where(function (Builder $q) use ($collectionId): void {
                $q->whereNull('collection_id');
                if ($collectionId !== null) {
                    $q->orWhere('collection_id', $collectionId);
                }
            })
            // Deterministic order (contract §1/§6): the specific event (beforeCreate/beforeUpdate/
            // beforeDelete/after*) before the generic *Save event, then priority ASC, then id ASC.
            // Portable across PostgreSQL, MySQL and MariaDB.
            ->orderByRaw("CASE WHEN event LIKE '%Save' THEN 1 ELSE 0 END")
            ->orderBy('priority')
            ->orderBy('id');
    }

    /** Safe public projection: never the signing secret. */
    public function safeMetadata(): array
    {
        return [
            'id' => $this->id,
            'app_id' => $this->app_id,
            'collection_id' => $this->collection_id,
            'event' => $this->event,
            'phase' => $this->phase,
            'target_kind' => $this->target_kind,
            'target_function_id' => $this->target_function_id,
            // A function target stores a non-delivered sentinel in `url`; never expose it as a URL.
            'url' => $this->isFunctionTarget() ? null : $this->url,
            'active' => (bool) $this->active,
            'priority' => (int) $this->priority,
            'timeout_ms' => $this->timeout_ms,
            'transform_allowed' => (bool) $this->transform_allowed,
            'description' => $this->description,
            'secret_version' => (int) $this->secret_version,
            'created_at' => optional($this->created_at)->toISOString(),
            'updated_at' => optional($this->updated_at)->toISOString(),
        ];
    }

    public static function phaseForEvent(string $event): string
    {
        return LifecycleHookEvent::from($event)->phase()->value;
    }

    public static function boot(): void
    {
        parent::boot();
        // Keep the denormalized phase column and the index-safe url_hash consistent, always.
        static::saving(function (self $hook): void {
            $hook->phase = self::phaseForEvent((string) $hook->event);
            $hook->url_hash = hash('sha256', (string) $hook->url);
        });
    }
}
