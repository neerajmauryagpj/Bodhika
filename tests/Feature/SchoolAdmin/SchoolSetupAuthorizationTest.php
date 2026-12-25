<?php

namespace Tests\Feature\SchoolAdmin;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Database\Seeders\AdminSeeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SchoolSetupAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private function school(string $name): School
    {
        return School::create([
            'name' => $name,
            'slug' => str($name)->slug(),
            'status' => 'active',
        ]);
    }

    private function userFor(School $school, string $roleName): User
    {
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        $permissions = $roleName === 'school-admin'
            ? ['view', 'create', 'edit', 'delete']
            : ($roleName === 'principal' ? ['view'] : []);

        $role->syncPermissions(collect($permissions)->map(
            fn (string $action) => Permission::firstOrCreate([
                'name' => "school-setup.{$action}",
                'guard_name' => 'web',
            ])
        ));

        $user = User::factory()->create([
            'school_id' => $school->id,
            'status' => 'active',
        ]);
        $user->assignRole($role);

        return $user;
    }

    public function test_principal_can_view_setup_pages_without_mutation_controls_or_write_access(): void
    {
        $school = $this->school('School One');
        $principal = $this->userFor($school, 'principal');

        $this->actingAs($principal)
            ->get('/school/classes')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('SchoolAdmin/Classes/Index')
                ->where('canManage', false)
                ->where('canDelete', false));

        $this->actingAs($principal)
            ->post('/school/classes', ['name' => 'Grade 1'])
            ->assertForbidden();
    }

    public function test_web_class_workflow_keeps_admin_access_and_rejects_duplicate_names(): void
    {
        $school = $this->school('School One');
        $admin = $this->userFor($school, 'school-admin');
        SchoolClass::create([
            'school_id' => $school->id,
            'name' => 'Grade 1',
        ]);

        $this->actingAs($admin)
            ->get('/school/classes')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('SchoolAdmin/Classes/Index')
                ->where('canManage', true)
                ->where('canDelete', true));

        $this->actingAs($admin)
            ->post('/school/classes', ['name' => 'Grade 1'])
            ->assertRedirect()
            ->assertSessionHasErrors('name');
    }

    public function test_web_class_can_reuse_a_name_after_the_previous_class_was_soft_deleted(): void
    {
        $school = $this->school('School One');
        $admin = $this->userFor($school, 'school-admin');
        $deletedClass = SchoolClass::create([
            'school_id' => $school->id,
            'name' => 'Grade 1',
        ]);
        $deletedClass->delete();

        $this->actingAs($admin)
            ->post('/school/classes', ['name' => 'Grade 1'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(
            1,
            SchoolClass::query()->where('school_id', $school->id)->where('name', 'Grade 1')->count()
        );
        $this->assertDatabaseHas('classes', [
            'id' => $deletedClass->id,
            'deleted_at' => $deletedClass->deleted_at,
        ]);
        $this->assertDatabaseHas('classes', [
            'school_id' => $school->id,
            'name' => 'Grade 1',
            'deleted_at' => null,
        ]);
    }

    public function test_super_admin_can_switch_school_context_and_create_classes_in_the_selected_school(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $superAdmin = $this->userFor($school, 'super-admin');
        $superAdmin->update(['school_id' => null]);

        $class = SchoolClass::create([
            'school_id' => $school->id,
            'name' => 'Grade 1',
        ]);
        $foreignClass = SchoolClass::create([
            'school_id' => $otherSchool->id,
            'name' => 'Foreign Grade',
        ]);

        $this->actingAs($superAdmin)
            ->post('/super-admin/school-context', ['school_id' => $school->id])
            ->assertRedirect();

        $this->actingAs($superAdmin)
            ->get('/school/classes')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('SchoolAdmin/Classes/Index')
                ->has('classes', 1)
                ->where('classes.0.id', $class->id)
                ->where('schoolContext.activeSchoolId', $school->id)
                ->where('canManage', true));

        foreach (['sections', 'subjects', 'shifts', 'holidays'] as $page) {
            $this->actingAs($superAdmin)->get("/school/{$page}")->assertOk();
        }

        $this->actingAs($superAdmin)
            ->post('/school/classes', ['name' => 'Grade 2'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('classes', [
            'school_id' => $school->id,
            'name' => 'Grade 2',
        ]);

        $this->actingAs($superAdmin)
            ->put("/school/classes/{$foreignClass->id}", ['name' => 'Changed'])
            ->assertNotFound();

        $this->actingAs($superAdmin)
            ->post('/super-admin/school-context', ['school_id' => $otherSchool->id])
            ->assertRedirect();

        $this->actingAs($superAdmin)
            ->post('/school/classes', ['name' => 'BA'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('classes', [
            'school_id' => $otherSchool->id,
            'name' => 'BA',
        ]);

        $this->actingAs($superAdmin)
            ->get('/school/classes')
            ->assertInertia(fn (Assert $page) => $page
                ->has('classes', 2)
                ->where('classes.0.school_id', $otherSchool->id)
                ->where('classes.1.school_id', $otherSchool->id));
    }

    public function test_admin_seeder_grants_school_setup_permissions_to_super_admin(): void
    {
        $this->seed(AdminSeeder::class);

        $superAdmin = User::query()->where('email', 'admin@genius-sms.test')->firstOrFail();

        foreach (['view', 'create', 'edit', 'delete'] as $action) {
            $this->assertTrue($superAdmin->can("school-setup.{$action}"));
        }
    }

    public function test_super_admin_can_open_setup_pages_before_a_school_exists(): void
    {
        $role = Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        $superAdmin = User::factory()->create(['school_id' => null]);
        $superAdmin->assignRole($role);

        $this->actingAs($superAdmin)
            ->get('/school/classes')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('SchoolAdmin/Classes/Index')
                ->has('classes', 0)
                ->where('canManage', false)
                ->where('canDelete', false));

        foreach (['sections', 'subjects', 'shifts', 'holidays'] as $page) {
            $this->actingAs($superAdmin)->get("/school/{$page}")->assertOk();
        }

        $this->actingAs($superAdmin)
            ->post('/school/classes', ['name' => 'Class without school'])
            ->assertRedirect(route('super-admin.dashboard'))
            ->assertSessionHas('error', 'Select a school before changing school data.');
    }

    public function test_web_section_cannot_reference_another_school_class_or_delete_a_used_section(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $admin = $this->userFor($school, 'school-admin');
        $foreignClass = SchoolClass::create([
            'school_id' => $otherSchool->id,
            'name' => 'Foreign Class',
        ]);

        $this->actingAs($admin)
            ->post('/school/sections', [
                'class_id' => $foreignClass->id,
                'name' => 'A',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('class_id');

        $class = SchoolClass::create([
            'school_id' => $school->id,
            'name' => 'Grade 2',
        ]);
        $section = Section::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'A',
        ]);
        Student::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'section_id' => $section->id,
            'first_name' => 'Student',
        ]);

        $this->actingAs($admin)
            ->delete('/school/sections/' . $section->id)
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('sections', [
            'id' => $section->id,
            'deleted_at' => null,
        ]);
    }

    public function test_web_shift_allows_equal_times_and_rejects_an_earlier_end_time(): void
    {
        $school = $this->school('School One');
        $admin = $this->userFor($school, 'school-admin');

        $this->actingAs($admin)
            ->post('/school/shifts', [
                'name' => 'Same-time shift',
                'start_time' => '08:00',
                'end_time' => '08:00',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('shifts', [
            'school_id' => $school->id,
            'name' => 'Same-time shift',
            'start_time' => '08:00',
            'end_time' => '08:00',
        ]);

        $this->actingAs($admin)
            ->post('/school/shifts', [
                'name' => 'Invalid shift',
                'start_time' => '09:00',
                'end_time' => '08:59',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('end_time');
    }
}
