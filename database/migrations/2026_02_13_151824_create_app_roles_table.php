<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_roles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('app_id')->constrained('apps')->cascadeOnDelete();
            $table->string('name'); // Human-readable: "Admin", "Content Manager"
            $table->string('slug'); // Machine-readable: "admin", "content-manager"
            $table->json('permissions'); // {"collections.read": true, "records.create": true, ...}
            $table->boolean('is_system')->default(false); // System roles can't be deleted
            $table->timestamps();

            $table->unique(['app_id', 'slug']);
        });

        // Seed default system roles for all existing apps
        $apps = \Modules\Apps\app\Models\App::all();

        foreach ($apps as $app) {
            $this->seedDefaultRoles($app->id);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_roles');
    }

    /**
     * Seed default system roles for an app.
     */
    protected function seedDefaultRoles(int $appId): void
    {
        $now = now();

        \Illuminate\Support\Facades\DB::table('app_roles')->insert([
            [
                'app_id' => $appId,
                'name' => 'Admin',
                'slug' => 'admin',
                'permissions' => json_encode([
                    'app.update' => true,
                    'app.delete' => true,
                    'members.manage' => true,
                    'roles.manage' => true,
                    'collections.create' => true,
                    'collections.read' => true,
                    'collections.update' => true,
                    'collections.delete' => true,
                    'records.create' => true,
                    'records.read' => true,
                    'records.update' => true,
                    'records.delete' => true,
                    'files.upload' => true,
                    'files.read' => true,
                    'files.delete' => true,
                    'analytics.read' => true,
                    'analytics.write' => true,
                    'apikeys.manage' => true,
                ]),
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'app_id' => $appId,
                'name' => 'Editor',
                'slug' => 'editor',
                'permissions' => json_encode([
                    'collections.create' => true,
                    'collections.read' => true,
                    'collections.update' => true,
                    'records.create' => true,
                    'records.read' => true,
                    'records.update' => true,
                    'records.delete' => true,
                    'files.upload' => true,
                    'files.read' => true,
                    'analytics.read' => true,
                ]),
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'app_id' => $appId,
                'name' => 'Viewer',
                'slug' => 'viewer',
                'permissions' => json_encode([
                    'collections.read' => true,
                    'records.read' => true,
                    'files.read' => true,
                    'analytics.read' => true,
                ]),
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }
};
