<?php

use App\Casts\EncryptedPluginConfig;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('app_plugins')) {
            DB::table('app_plugins')->orderBy('id')->each(function (object $row): void {
                if (EncryptedPluginConfig::isEncrypted($row->config)) {
                    return;
                }

                DB::table('app_plugins')->where('id', $row->id)->update([
                    'config' => EncryptedPluginConfig::encode(
                        EncryptedPluginConfig::decodeDatabaseValue($row->config),
                    ),
                ]);
            });
        }

        if (Schema::hasTable('app_roles')) {
            DB::table('app_roles')->where('slug', 'admin')->orderBy('id')->each(function (object $role): void {
                $permissions = json_decode($role->permissions ?? '{}', true) ?: [];

                foreach (['plugin.read', 'plugin.manage', 'devtools.read', 'devtools.replay'] as $permission) {
                    $permissions[$permission] = true;
                }

                DB::table('app_roles')->where('id', $role->id)->update([
                    'permissions' => json_encode($permissions),
                ]);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('app_roles')) {
            return;
        }

        DB::table('app_roles')->where('slug', 'admin')->orderBy('id')->each(function (object $role): void {
            $permissions = json_decode($role->permissions ?? '{}', true) ?: [];

            foreach (['plugin.read', 'plugin.manage', 'devtools.read', 'devtools.replay'] as $permission) {
                unset($permissions[$permission]);
            }

            DB::table('app_roles')->where('id', $role->id)->update([
                'permissions' => json_encode($permissions),
            ]);
        });

        // Encrypted configuration intentionally remains encrypted on rollback.
    }
};
