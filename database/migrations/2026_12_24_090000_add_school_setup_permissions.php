<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $permissions = collect(['view', 'create', 'edit', 'delete'])
            ->map(fn (string $action) => Permission::firstOrCreate([
                'name' => "school-setup.{$action}",
                'guard_name' => 'web',
            ]));

        $schoolAdmin = Role::query()->where(['name' => 'school-admin', 'guard_name' => 'web'])->first();
        $schoolAdmin?->givePermissionTo($permissions);

        $principal = Role::query()->where(['name' => 'principal', 'guard_name' => 'web'])->first();
        $principal?->givePermissionTo($permissions->first());

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permissionIds = Permission::query()
            ->where('guard_name', 'web')
            ->whereIn('name', [
                'school-setup.view',
                'school-setup.create',
                'school-setup.edit',
                'school-setup.delete',
            ])
            ->pluck('id');

        DB::table(config('permission.table_names.role_has_permissions'))
            ->whereIn(config('permission.column_names.permission_pivot_key'), $permissionIds)
            ->delete();

        Permission::query()->whereIn('id', $permissionIds)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
