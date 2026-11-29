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
use Illuminate\Support\Str;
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
     * Role lookups made through this instance, by user id and by slug.
     *
     * REL-04: these used to live in Cache::memo(), which writes through to the shared
     * store, so a membership change or a role edit kept granting for up to 60 / 300
     * seconds after it was committed. Held on the instance instead, they last as long as
     * the request that resolved the app and no longer.
     *
     * @var array<int, string|null>
     */
    protected array $roleSlugsByUser = [];

    /** @var array<string, AppRole|null> */
    protected array $rolesBySlug = [];

    /**
     * Get the factory for the model.
     */
    protected static function newFactory(): \Modules\Apps\database\factories\AppFactory
    {
        return \Modules\Apps\database\factories\AppFactory::new();
    }

    /**
     * Boot the model: auto-seed default roles when an app is created.
     *
     * Keys are not seeded here. A key nobody was shown is an unusable credential, so
     * AppService::provision() issues the app's first key explicitly and returns its
     * value once to whoever created the app.
     */
    protected static function booted(): void
    {
        static::created(function (App $app): void {
            AppRole::seedDefaults($app);
        });
    }

    /**
     * The slug an app name maps to before any collision suffix: Str::slug() of the name,
     * "app" when nothing of the name survives slugging, capped at the column length.
     */
    public static function baseSlug(string $name): string
    {
        return substr(Str::slug($name) ?: 'app', 0, 255);
    }

    /**
     * The stem a collision suffix is appended to ("<stem>-xxxxxx" fits the column).
     */
    public static function slugStem(string $base): string
    {
        return rtrim(substr($base, 0, 248), '-');
    }

    /**
     * Whether an active app already uses this name, compared by base slug ("My App" and
     * "my-app" are the same name). An app whose slug got a collision suffix (because a
     * deleted app holds its base slug) still counts under its name. Deleted apps never do.
     */
    public static function nameTaken(string $name, ?int $ignoreId = null): bool
    {
        $base = static::baseSlug($name);
        $stem = static::slugStem($base);

        return static::query()
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->where(fn ($query) => $query
                ->where('slug', $base)
                ->orWhere(fn ($query) => $query
                    ->where('slug', 'like', $stem.'-%')
                    ->whereRaw('length(slug) = ?', [strlen($stem) + 7])))
            ->get(['id', 'name', 'slug'])
            ->contains(fn (App $app): bool => $app->slug === $base || static::baseSlug($app->name) === $base);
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
     * Get the role slug for a user on this app (memoized on this instance).
     */
    public function getUserRoleSlug(User $user): ?string
    {
        if ($this->owner_id === $user->id) {
            return 'admin';
        }

        if (! array_key_exists($user->id, $this->roleSlugsByUser)) {
            $this->roleSlugsByUser[$user->id] = $this->users()
                ->where('user_id', $user->id)
                ->first()?->pivot?->role;
        }

        return $this->roleSlugsByUser[$user->id];
    }

    /**
     * Get the AppRole model for a user on this app (memoized on this instance).
     */
    public function getUserRole(User $user): ?AppRole
    {
        $slug = $this->getUserRoleSlug($user);

        if (! $slug) {
            return null;
        }

        if (! array_key_exists($slug, $this->rolesBySlug)) {
            $this->rolesBySlug[$slug] = $this->roles()->where('slug', $slug)->first();
        }

        return $this->rolesBySlug[$slug];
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
     * Whether the user's membership resolves to the app's system Admin role, not to a
     * custom role named or slugged "admin". The owner is not covered here: callers
     * check ownership themselves.
     */
    public function userHasSystemAdminRole(User $user): bool
    {
        if ($this->getUserRoleSlug($user) !== AppRole::SYSTEM_ADMIN_SLUG) {
            return false;
        }

        return $this->getUserRole($user)?->isSystemAdmin() === true;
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
     * Forget the role lookups this instance has made, for a caller that changes a
     * membership or a role and then asks again within the same request.
     */
    public function flushPermissionCache(): void
    {
        $this->roleSlugsByUser = [];
        $this->rolesBySlug = [];
    }
}
