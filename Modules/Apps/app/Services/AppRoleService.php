<?php

namespace Modules\Apps\app\Services;

use Illuminate\Database\Eloquent\Collection;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppRole;

class AppRoleService
{
    /**
     * List all roles for an app.
     */
    public function listForApp(App $app): Collection
    {
        return $app->roles()->orderBy('is_system', 'desc')->orderBy('name')->get();
    }

    /**
     * Create a custom role for an app.
     *
     * @param  array{name: string, slug: string, permissions: array<string, bool>}  $data
     */
    public function create(App $app, array $data): AppRole
    {
        return AppRole::query()->create([
            'app_id' => $app->id,
            'name' => $data['name'],
            'slug' => $data['slug'],
            'permissions' => $data['permissions'],
            'is_system' => false,
        ]);
    }

    /**
     * Update a role's name, slug, or permissions.
     *
     * @param  array{name?: string, slug?: string, permissions?: array<string, bool>}  $data
     */
    public function update(AppRole $role, array $data): AppRole
    {
        $updateData = [];

        if (isset($data['name'])) {
            $updateData['name'] = $data['name'];
        }

        if (isset($data['slug'])) {
            $updateData['slug'] = $data['slug'];
        }

        if (isset($data['permissions'])) {
            // For system roles, merge permissions (don't replace entirely)
            // For custom roles, replace permissions entirely
            $updateData['permissions'] = $role->is_system
                ? array_merge($role->permissions ?? [], $data['permissions'])
                : $data['permissions'];
        }

        $role->update($updateData);

        // Flush the parent app's permission cache since roles changed
        $role->app->flushPermissionCache();

        return $role->fresh();
    }

    /**
     * Delete a custom role.
     * System roles cannot be deleted.
     */
    public function delete(AppRole $role): bool
    {
        if ($role->is_system) {
            return false;
        }

        // Before deleting, reassign users with this role to 'viewer'
        $role->app->users()
            ->wherePivot('role', $role->slug)
            ->each(function ($user) use ($role): void {
                $role->app->users()->updateExistingPivot($user->id, ['role' => 'viewer']);
            });

        $role->app->flushPermissionCache();

        return $role->delete();
    }
}
