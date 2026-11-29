<?php

namespace Modules\Apps\app\Models;

use App\Enums\Permission;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppRole extends Model
{
    use HasFactory;

    /**
     * The slug of the system Admin role that seedDefaults() creates for every app.
     * Custom roles are always created with `is_system = false`, so a custom role that
     * reuses this slug or the name "Admin" is not the system Admin role.
     */
    public const SYSTEM_ADMIN_SLUG = 'admin';

    protected $fillable = [
        'app_id',
        'name',
        'slug',
        'permissions',
        'is_system',
    ];

    /**
     * Get the factory for the model.
     */
    protected static function newFactory(): \Modules\Apps\database\factories\AppRoleFactory
    {
        return \Modules\Apps\database\factories\AppRoleFactory::new();
    }

    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'is_system' => 'boolean',
        ];
    }

    /**
     * Get the app this role belongs to.
     */
    public function app(): BelongsTo
    {
        return $this->belongsTo(App::class);
    }

    /**
     * Check if this role has a specific permission.
     */
    public function hasPermission(Permission|string $permission): bool
    {
        $key = $permission instanceof Permission ? $permission->value : $permission;

        return ($this->permissions[$key] ?? false) === true;
    }

    /**
     * Whether this is the app's system Admin role: `is_system` and the reserved slug.
     * Neither can be set by a custom role (AppRoleService::create forces `is_system`
     * to false), so the name alone never counts.
     */
    public function isSystemAdmin(): bool
    {
        return $this->is_system === true && $this->slug === self::SYSTEM_ADMIN_SLUG;
    }

    /**
     * Check if this role has any of the given permissions.
     *
     * @param  array<Permission|string>  $permissions
     */
    public function hasAnyPermission(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if this role has all of the given permissions.
     *
     * @param  array<Permission|string>  $permissions
     */
    public function hasAllPermissions(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if (! $this->hasPermission($permission)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Create default system roles for an app.
     *
     * @return array<AppRole>
     */
    public static function seedDefaults(App $app): array
    {
        $roles = [];

        $roles[] = self::query()->create([
            'app_id' => $app->id,
            'name' => 'Admin',
            'slug' => self::SYSTEM_ADMIN_SLUG,
            'permissions' => Permission::adminDefaults(),
            'is_system' => true,
        ]);

        $roles[] = self::query()->create([
            'app_id' => $app->id,
            'name' => 'Editor',
            'slug' => 'editor',
            'permissions' => Permission::editorDefaults(),
            'is_system' => true,
        ]);

        $roles[] = self::query()->create([
            'app_id' => $app->id,
            'name' => 'Viewer',
            'slug' => 'viewer',
            'permissions' => Permission::viewerDefaults(),
            'is_system' => true,
        ]);

        return $roles;
    }
}
