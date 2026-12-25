<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        // Create roles
        $roles = [
            'super-admin',
            'school-admin',
            'principal',
            'teacher',
            'accountant',
            'librarian',
            'receptionist',
            'student',
            'parent',
            'driver',
            'warden',
            'store-manager',
        ];

        foreach ($roles as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $schoolSetupPermissions = collect(['view', 'create', 'edit', 'delete'])
            ->map(fn (string $action) => Permission::firstOrCreate([
                'name' => "school-setup.{$action}",
                'guard_name' => 'web',
            ]));

        Role::query()
            ->where(['name' => 'super-admin', 'guard_name' => 'web'])
            ->firstOrFail()
            ->givePermissionTo($schoolSetupPermissions);

        // Create super admin
        $admin = User::firstOrCreate(
            ['email' => 'admin@genius-sms.test'],
            [
                'name'     => 'Super Admin',
                'password' => bcrypt('password'),
                'status'   => 'active',
            ]
        );

        $admin->assignRole('super-admin');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
