<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Apps\app\Models\App;

/**
 * A durable AFTER-hook delivery (post-commit, at-least-once). Enqueued inside the record transaction
 * so a rolled-back write leaves no row. target_url is snapshotted at enqueue; the worker delivers to
 * it and never re-reads the live hook url. Claim/fence via claimed_at/claimed_by (mirrors webhooks).
 *
 * @property string $status queued|processing|retry_pending|delivered|failed|cancelled
 */
class LifecycleHookDelivery extends Model
{
    use HasFactory;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_RETRY_PENDING = 'retry_pending';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public const TERMINAL = [self::STATUS_DELIVERED, self::STATUS_FAILED, self::STATUS_CANCELLED];

    protected $fillable = [
        'hook_id', 'app_id', 'event', 'target_url', 'record_id', 'payload',
        'correlation_id', 'status', 'attempts', 'next_attempt_at', 'claimed_at',
        'claimed_by', 'last_attempt_at', 'last_status_code', 'last_error_code',
        'response_summary', 'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'last_status_code' => 'integer',
            'next_attempt_at' => 'datetime',
            'claimed_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    public function hook(): BelongsTo
    {
        return $this->belongsTo(LifecycleHook::class, 'hook_id');
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL, true);
    }
}
