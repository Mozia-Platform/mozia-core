<?php

namespace Modules\Apps\database\factories;

use App\Enums\Permission;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppRole;

/**
 * @extends Factory<AppRole>
 */
class AppRoleFactory extends Factory
{
    protected $model = AppRole::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->jobTitle();

        return [
            'app_id' => App::factory(),
            'name' => $name,
            'slug' => Str::slug($name),
            'permissions' => Permission::viewerDefaults(),
            'is_system' => false,
        ];
    }

    /**
     * Create an admin system role.
     */
    public function admin(): static
    {
        return $this->state(fn () => [
            'name' => 'Admin',
            'slug' => 'admin',
            'permissions' => Permission::adminDefaults(),
            'is_system' => true,
        ]);
    }

    /**
     * Create an editor system role.
     */
    public function editor(): static
    {
        return $this->state(fn () => [
            'name' => 'Editor',
            'slug' => 'editor',
            'permissions' => Permission::editorDefaults(),
            'is_system' => true,
        ]);
    }

    /**
     * Create a viewer system role.
     */
    public function viewer(): static
    {
        return $this->state(fn () => [
            'name' => 'Viewer',
            'slug' => 'viewer',
            'permissions' => Permission::viewerDefaults(),
            'is_system' => true,
        ]);
    }

    /**
     * Create a custom role with specific permissions.
     *
     * @param  array<string, bool>  $permissions
     */
    public function withPermissions(array $permissions): static
    {
        return $this->state(fn () => [
            'permissions' => $permissions,
            'is_system' => false,
        ]);
    }
}
