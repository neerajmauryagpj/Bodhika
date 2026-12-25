<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $superAdmin = Role::query()->where([
            'name' => 'super-admin',
            'guard_name' => 'web',
        ])->first();

        $permissions = Permission::query()
            ->where('guard_name', 'web')
            ->whereIn('name', [
                'school-setup.view',
                'school-setup.create',
                'school-setup.edit',
                'school-setup.delete',
            ])
            ->get();

        $superAdmin?->givePermissionTo($permissions);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $superAdmin = Role::query()->where([
            'name' => 'super-admin',
            'guard_name' => 'web',
        ])->first();

        $permissions = Permission::query()
            ->where('guard_name', 'web')
            ->whereIn('name', [
                'school-setup.view',
                'school-setup.create',
                'school-setup.edit',
                'school-setup.delete',
            ])
            ->get();

        $superAdmin?->revokePermissionTo($permissions);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
