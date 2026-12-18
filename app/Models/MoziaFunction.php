<?php

namespace App\Models;

use App\Casts\EncryptedPluginConfig;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Apps\app\Models\App;

/**
 * An app-scoped OSS Functions Runtime function (Core 1.6.0). The code lives in immutable
 * FunctionRevisions; this row holds config and the pointer to the active revision. Executed
 * OUT-OF-PROCESS in an isolated sandbox — never in the Laravel process. The non-secret `env` map is
 * encrypted at rest; real secrets live in function_secrets. Class is `MoziaFunction` because
 * `Function` is a reserved word; the table is `functions`.
 *
 * @property int $id
 * @property int $app_id
 * @property string $name
 * @property string $runtime
 * @property int|null $active_revision_id
 * @property int $timeout_ms
 * @property int $memory_mb
 * @property int $max_concurrency
 * @property string $invoke_auth
 * @property bool $allow_net
 * @property bool $active
 */
class MoziaFunction extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'functions';

    protected $fillable = [
        'app_id', 'name', 'runtime', 'description', 'active_revision_id', 'env', 'allow_env',
        'timeout_ms', 'memory_mb', 'max_concurrency', 'invoke_auth', 'app_user_access',
        'execution_identity', 'service_grants', 'allow_net', 'active',
        'created_by_type', 'created_by_id',
    ];

    /** The encrypted env map never appears in array/JSON output. */
    protected $hidden = ['env'];

    protected function casts(): array
    {
        return [
            'active_revision_id' => 'integer',
            'allow_env' => 'array',
            'app_user_access' => 'array',
            'service_grants' => 'array',
            'timeout_ms' => 'integer',
            'memory_mb' => 'integer',
            'max_concurrency' => 'integer',
            'allow_net' => 'boolean',
            'active' => 'boolean',
            'env' => EncryptedPluginConfig::class,
        ];
    }

    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(FunctionRevision::class, 'function_id');
    }

    public function activeRevision(): BelongsTo
    {
        return $this->belongsTo(FunctionRevision::class, 'active_revision_id');
    }

    public function secrets(): HasMany
    {
        return $this->hasMany(FunctionSecret::class, 'function_id');
    }

    public function invocations(): HasMany
    {
        return $this->hasMany(FunctionInvocation::class, 'function_id');
    }

    /** The invoke_auth set (server|dashboard|app_user). */
    public function invokeAuthSet(): array
    {
        return array_values(array_filter(explode(',', (string) $this->invoke_auth)));
    }

    /**
     * Whether an authenticated app-user principal may invoke this function (Core 1.6.0 M3).
     *
     * The coarse opt-in is `invoke_auth` containing `app_user`; this adds tenant isolation (the app user
     * must belong to this function's app) and the optional per-function allow-list `app_user_access`
     * (null = any app user of the app). Public/unauthenticated callers never reach here.
     */
    public function appUserCanInvoke(\App\Support\PrincipalDTO $principal, App $app): bool
    {
        if (! $principal->isAppUser() || $principal->appUserId === null) {
            return false;
        }
        // Tenant isolation: the principal, the function and the route app must be the same app.
        if ($principal->appId !== (int) $app->id || (int) $this->app_id !== (int) $app->id) {
            return false;
        }
        if (! in_array('app_user', $this->invokeAuthSet(), true)) {
            return false;
        }

        $policy = $this->app_user_access;
        if (! is_array($policy) || ! isset($policy['app_user_ids']) || ! is_array($policy['app_user_ids'])) {
            return true; // no allow-list => any authenticated app user of the app
        }

        $allowed = array_map('intval', $policy['app_user_ids']);

        return in_array((int) $principal->appUserId, $allowed, true);
    }

    /** Whether this function runs with an explicit, admin-granted SERVICE identity (vs caller-scoped). */
    public function isServiceScoped(): bool
    {
        return $this->execution_identity === 'service';
    }

    /**
     * The granted service capabilities (subset of records.read / records.write) — only meaningful when
     * execution_identity is `service`. Empty = no Core access even for a service-scoped function.
     *
     * @return array<int,string>
     */
    public function serviceGrants(): array
    {
        $grants = is_array($this->service_grants) ? $this->service_grants : [];

        return array_values(array_intersect(['records.read', 'records.write'], $grants));
    }

    /** Safe metadata for API/dashboard — never source or secrets. */
    public function safeMetadata(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'runtime' => $this->runtime,
            'description' => $this->description,
            'active' => $this->active,
            'active_revision_id' => $this->active_revision_id,
            'timeout_ms' => $this->timeout_ms,
            'memory_mb' => $this->memory_mb,
            'max_concurrency' => $this->max_concurrency,
            'invoke_auth' => $this->invokeAuthSet(),
            'app_user_access' => $this->app_user_access,
            'execution_identity' => $this->execution_identity ?? 'caller',
            'service_grants' => $this->serviceGrants(),
            'allow_net' => $this->allow_net,
            'allow_env' => $this->allow_env ?? [],
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
