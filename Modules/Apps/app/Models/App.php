<?php

namespace Modules\Apps\app\Models;

use App\Enums\Permission;
use App\Models\AppPlugin;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Modules\Analytics\app\Models\Analytic;
use Modules\APIKeys\app\Models\ApiKey;
use Modules\Collections\app\Models\Collection;
use Modules\Files\app\Models\File;
use Modules\Records\app\Models\Record;

class App extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'name',
        'slug',
        'owner_id',
        'description',
    ];

    /**
     * Get the factory for the model.
     */
    protected static function newFactory(): \Modules\Apps\database\factories\AppFactory
    {
        return \Modules\Apps\database\factories\AppFactory::new();
    }

    /**
     * Boot the model: auto-seed default roles and keys when an app is created.
     */
    protected static function booted(): void
    {
        static::created(function (App $app): void {
            AppRole::seedDefaults($app);
            AppKey::seedDefaults($app);
        });
    }

    /**
     * Get the owner of this app.
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Get all users who have access to this app.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'app_user')
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Get all app-level users (SDK users) for this app.
     */
    public function appUsers(): HasMany
    {
        return $this->hasMany(AppUser::class);
    }

    /**
     * Get all defined roles for this app.
     */
    public function roles(): HasMany
    {
        return $this->hasMany(AppRole::class);
    }

    /**
     * Get all collections for this app.
     */
    public function collections(): HasMany
    {
        return $this->hasMany(Collection::class);
    }

    /**
     * Get all records for this app.
     */
    public function records(): HasMany
    {
        return $this->hasMany(Record::class);
    }

    /**
     * Get all files for this app.
     */
    public function files(): HasMany
    {
        return $this->hasMany(File::class);
    }

    /**
     * Get all API keys for this app.
     */
    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class);
    }

    /**
     * Get all analytics for this app.
     */
    public function analytics(): HasMany
    {
        return $this->hasMany(Analytic::class);
    }

    /**
     * Get all Parse-style keys for this app.
     */
    public function appKeys(): HasMany
    {
        return $this->hasMany(AppKey::class);
    }

    /**
     * Get all sessions for this app.
     */
    public function appSessions(): HasMany
    {
        return $this->hasMany(AppSession::class);
    }

    /**
     * Get all installations for this app.
     */
    public function installations(): HasMany
    {
        return $this->hasMany(Installation::class);
    }

    /**
     * Get all enabled plugins for this app.
     */
    public function plugins(): HasMany
    {
        return $this->hasMany(AppPlugin::class);
    }

    /**
     * Get the role slug for a user on this app (cached per request).
     */
    public function getUserRoleSlug(User $user): ?string
    {
        if ($this->owner_id === $user->id) {
            return 'admin';
        }

        return Cache::memo()->remember(
            "mozia:app:{$this->id}:user:{$user->id}:role_slug",
            60,
            fn () => $this->users()
                ->where('user_id', $user->id)
                ->first()?->pivot?->role,
        );
    }

    /**
     * Get the AppRole model for a user on this app (cached per request).
     */
    public function getUserRole(User $user): ?AppRole
    {
        $slug = $this->getUserRoleSlug($user);

        if (! $slug) {
            return null;
        }

        return Cache::memo()->remember(
            "mozia:app:{$this->id}:role:{$slug}",
            300,
            fn () => $this->roles()->where('slug', $slug)->first(),
        );
    }

    /**
     * Check if a user has a specific permission on this app.
     * App owners always have all permissions.
     */
    public function userHasPermission(User $user, Permission|string $permission): bool
    {
        if ($this->owner_id === $user->id) {
            return true;
        }

        $role = $this->getUserRole($user);

        return $role !== null && $role->hasPermission($permission);
    }

    /**
     * Check if a user has any of the given permissions.
     *
     * @param  array<Permission|string>  $permissions
     */
    public function userHasAnyPermission(User $user, array $permissions): bool
    {
        if ($this->owner_id === $user->id) {
            return true;
        }

        $role = $this->getUserRole($user);

        return $role !== null && $role->hasAnyPermission($permissions);
    }

    /**
     * Check if a user has a specific role on this app.
     */
    public function userHasRole(User $user, string $role): bool
    {
        if ($this->owner_id === $user->id) {
            return true;
        }

        return $this->getUserRoleSlug($user) === $role;
    }

    /**
     * Check if a user has at least the given access level.
     *
     * @param  array<string>  $roles
     */
    public function userHasAnyRole(User $user, array $roles): bool
    {
        if ($this->owner_id === $user->id) {
            return true;
        }

        $slug = $this->getUserRoleSlug($user);

        return $slug !== null && in_array($slug, $roles);
    }

    /**
     * Check if a user belongs to this app (any role or owner).
     */
    public function userBelongsToApp(User $user): bool
    {
        return $this->owner_id === $user->id || $this->getUserRoleSlug($user) !== null;
    }

    /**
     * Flush cached role/permission data for this app.
     */
    public function flushPermissionCache(): void
    {
        // Memo cache is per-request, so we clear the longer-lived keys
        foreach ($this->users as $user) {
            Cache::forget("mozia:app:{$this->id}:user:{$user->id}:role_slug");
        }

        if ($this->owner) {
            Cache::forget("mozia:app:{$this->id}:user:{$this->owner_id}:role_slug");
        }

        foreach ($this->roles as $role) {
            Cache::forget("mozia:app:{$this->id}:role:{$role->slug}");
        }
    }
}
