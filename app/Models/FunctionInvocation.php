<?php

namespace App\Models;

use App\Enums\FunctionInvocationStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Apps\app\Models\App;

/**
 * A function invocation (Core 1.6.0): the transactional-outbox row, claim-fenced work item, and
 * execution audit record. result/logs are bounded and secret-redacted before persistence.
 *
 * @property int $id
 * @property int $function_id
 * @property int|null $revision_id
 * @property string $correlation_id
 * @property string $mode
 * @property string $trigger
 * @property int $depth
 * @property string $status
 * @property int $attempts
 */
class FunctionInvocation extends Model
{
    use HasFactory;

    protected $fillable = [
        'function_id', 'revision_id', 'app_id', 'correlation_id', 'mode', 'trigger',
        'caller_type', 'caller_id', 'depth', 'input', 'status', 'attempts', 'next_attempt_at',
        'claimed_at', 'claimed_by', 'started_at', 'finished_at', 'duration_ms', 'exit_code',
        'result', 'error_code', 'error_message', 'logs', 'truncated',
    ];

    protected function casts(): array
    {
        return [
            'depth' => 'integer',
            'attempts' => 'integer',
            'duration_ms' => 'integer',
            'exit_code' => 'integer',
            'truncated' => 'boolean',
            'status' => FunctionInvocationStatus::class,
            'next_attempt_at' => 'datetime',
            'claimed_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function function(): BelongsTo
    {
        return $this->belongsTo(MoziaFunction::class, 'function_id');
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    /** Safe view for API/dashboard — result is already bounded; logs already redacted at write time. */
    /**
     * @param  bool  $includeBody  include the result body (sync responses)
     * @param  bool  $includeDiagnostics  include logs + error_message (owner/admin only; NOT an app user)
     */
    public function safeView(bool $includeBody = false, bool $includeDiagnostics = true): array
    {
        $base = [
            'id' => $this->id,
            'function_id' => $this->function_id,
            'revision_id' => $this->revision_id,
            'correlation_id' => $this->correlation_id,
            'mode' => $this->mode,
            'trigger' => $this->trigger,
            'status' => $this->status->value,
            'attempts' => $this->attempts,
            'depth' => $this->depth,
            'duration_ms' => $this->duration_ms,
            'exit_code' => $this->exit_code,
            'error_code' => $this->error_code,
            'truncated' => $this->truncated,
            'started_at' => $this->started_at,
            'finished_at' => $this->finished_at,
            'created_at' => $this->created_at,
        ];

        if ($includeBody) {
            $base['result'] = $this->result !== null ? json_decode((string) $this->result, true) : null;
            // Logs and the raw error message are operator/author diagnostics — never shown to an app
            // user (they can carry internal detail about other records the function touched).
            if ($includeDiagnostics) {
                $base['logs'] = $this->logs;
                $base['error_message'] = $this->error_message;
            }
        }

        return $base;
    }
}
