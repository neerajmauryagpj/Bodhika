<?php

namespace Tests\Feature\SchoolAdmin;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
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
