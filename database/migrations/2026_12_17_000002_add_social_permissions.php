<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Social content permissions for existing databases (fresh installs get
     * them from PermissionSeeder). Granted to superadmin & manager by
     * default; adjustable per role in Roles & Permissions.
     */
    private const PERMISSIONS = [
        'social-menu', 'social-list', 'social-create', 'social-edit',
        'social-delete', 'social-publish', 'social-setting',
    ];

    private const ROLES = ['superadmin', 'manager'];

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $guards = DB::table('roles')->whereIn('name', self::ROLES)->distinct()->pluck('guard_name');
        if ($guards->isEmpty()) {
            $guards = collect(['sanctum']);
        }

        foreach ($guards as $guard) {
            foreach (self::PERMISSIONS as $name) {
                $permissionId = DB::table('permissions')->where('name', $name)->where('guard_name', $guard)->value('id')
                    ?? DB::table('permissions')->insertGetId(['name' => $name, 'guard_name' => $guard, 'created_at' => now(), 'updated_at' => now()]);

                foreach (DB::table('roles')->whereIn('name', self::ROLES)->where('guard_name', $guard)->pluck('id') as $roleId) {
                    DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }
        $ids = DB::table('permissions')->whereIn('name', self::PERMISSIONS)->pluck('id');
        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
