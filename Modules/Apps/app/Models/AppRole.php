<?php

namespace Modules\Apps\app\Models;

use App\Enums\Permission;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppRole extends Model
{
    use HasFactory;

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
            'slug' => 'admin',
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
