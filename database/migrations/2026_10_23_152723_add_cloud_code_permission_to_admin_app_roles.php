<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('app_roles')
            ->where('slug', 'admin')
            ->orderBy('id')
            ->each(function (object $role): void {
                $permissions = json_decode($role->permissions ?? '{}', true) ?: [];
                $permissions['cloud-code.manage'] = true;

                DB::table('app_roles')->where('id', $role->id)->update([
                    'permissions' => json_encode($permissions),
                ]);
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('app_roles')
            ->where('slug', 'admin')
            ->orderBy('id')
            ->each(function (object $role): void {
                $permissions = json_decode($role->permissions ?? '{}', true) ?: [];
                unset($permissions['cloud-code.manage']);

                DB::table('app_roles')->where('id', $role->id)->update([
                    'permissions' => json_encode($permissions),
                ]);
            });
    }
};
