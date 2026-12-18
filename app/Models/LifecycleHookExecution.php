<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Apps\app\Models\App;

/**
 * One recorded invocation of a lifecycle hook (before synchronous or after asynchronous). Audit
 * history that survives hook deletion. error_reason is redacted and never holds a secret.
 *
 * @property string $outcome allowed|transformed|rejected|delivered|failed|timeout|blocked|skipped
 */
class LifecycleHookExecution extends Model
{
    use HasFactory;

    public const UPDATED_AT = null; // append-only; created_at only

    protected $fillable = [
        'hook_id', 'app_id', 'event', 'phase', 'url', 'record_id', 'outcome',
        'status_code', 'duration_ms', 'attempt', 'error_reason', 'correlation_id',
    ];

    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
            'duration_ms' => 'integer',
            'attempt' => 'integer',
            'created_at' => 'datetime',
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
}
