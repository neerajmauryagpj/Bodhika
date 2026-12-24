<?php

namespace Tests\Feature\Api;

use App\Models\FeeCategory;
use App\Models\FeePayment;
use App\Models\FeeStructure;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FeeManagementApiControllerTest extends TestCase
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

    private function authenticateForSchool(School $school, array $permissionNames, string $roleName = 'school-admin'): User
    {
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        $permissions = collect($permissionNames)->map(
            fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web'])
        );
        $role->syncPermissions($permissions);

        $user = User::factory()->create([
            'school_id' => $school->id,
            'status' => 'active',
        ]);
        $user->assignRole($role);
        Sanctum::actingAs($user, ['mobile:*']);

        return $user;
    }

    private function makeClass(School $school, string $name = 'Class 1'): SchoolClass
    {
        return SchoolClass::create([
            'school_id' => $school->id,
            'name' => $name,
        ]);
    }

    private function makeStudent(School $school, SchoolClass $class, array $attributes = []): Student
    {
        return Student::create(array_merge([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'first_name' => 'Sam',
            'last_name' => 'Student',
            'status' => 'active',
        ], $attributes));
    }

    public function test_fee_categories_and_structures_are_scoped_and_referenced_categories_are_protected(): void
    {
        $school = $this->school('Finance School');
        $otherSchool = $this->school('Other Finance School');
        $this->authenticateForSchool($school, ['fees.view', 'fees.structure']);
        $class = $this->makeClass($school);
        $this->getJson('/api/v1/school/fees/classes')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Class 1');
        $category = FeeCategory::create([
            'school_id' => $school->id,
            'name' => 'Tuition',
            'type' => 'tuition',
            'is_active' => true,
        ]);
        FeeCategory::create([
            'school_id' => $otherSchool->id,
            'name' => 'Foreign Tuition',
            'type' => 'tuition',
            'is_active' => true,
        ]);

        $structure = $this->postJson('/api/v1/school/fees/structures', [
            'class_id' => $class->id,
            'fee_category_id' => $category->id,
            'academic_year' => '2026-2027',
            'amount' => 1200,
            'frequency' => 'monthly',
            'is_active' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('data.amount', 1200)
            ->json('data');

        $this->getJson('/api/v1/school/fees/categories')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Tuition');
        $this->getJson('/api/v1/school/fees/structures')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $structure['id']);
        $this->deleteJson("/api/v1/school/fees/categories/{$category->id}")
            ->assertStatus(409);

        $this->deleteJson("/api/v1/school/fees/structures/{$structure['id']}")
            ->assertOk();
        $this->deleteJson("/api/v1/school/fees/categories/{$category->id}")
            ->assertOk();
    }

    public function test_fee_collection_uses_the_school_fee_structure_and_creates_partial_receipt(): void
    {
        $school = $this->school('Collection School');
        $otherSchool = $this->school('Foreign Collection School');
        $this->authenticateForSchool($school, ['fees.view', 'fees.collect']);
        $class = $this->makeClass($school);
        $foreignClass = $this->makeClass($otherSchool, 'Foreign Class');
        $student = $this->makeStudent($school, $class);
        $foreignStudent = $this->makeStudent($otherSchool, $foreignClass, ['first_name' => 'Sam']);
        $this->getJson('/api/v1/school/fees/students?search=Sam')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.full_name', 'Sam Student');
        $category = FeeCategory::create([
            'school_id' => $school->id,
            'name' => 'Tuition',
            'type' => 'tuition',
            'is_active' => true,
        ]);
        $structure = FeeStructure::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'fee_category_id' => $category->id,
            'academic_year' => '2026-2027',
            'amount' => 1200,
            'frequency' => 'monthly',
            'is_active' => true,
        ]);
        $foreignCategory = FeeCategory::create([
            'school_id' => $otherSchool->id,
            'name' => 'Foreign Fee',
            'type' => 'other',
            'is_active' => true,
        ]);
        $foreignStructure = FeeStructure::create([
            'school_id' => $otherSchool->id,
            'class_id' => $foreignClass->id,
            'fee_category_id' => $foreignCategory->id,
            'academic_year' => '2026-2027',
            'amount' => 500,
            'frequency' => 'monthly',
            'is_active' => true,
        ]);

        $payment = $this->postJson('/api/v1/school/fees/payments', [
            'student_id' => $student->id,
            'fee_structure_id' => $structure->id,
            'amount_due' => 1,
            'amount_paid' => 500,
            'payment_date' => '2026-12-01',
            'method' => 'cash',
            'status' => 'paid',
        ])
            ->assertCreated()
            ->assertJsonPath('data.amount_due', 1200)
            ->assertJsonPath('data.amount_paid', 500)
            ->assertJsonPath('data.balance', 700)
            ->assertJsonPath('data.status', 'partial')
            ->json('data');
        $this->getJson("/api/v1/school/fees/payments/{$payment['id']}")
            ->assertOk()
            ->assertJsonPath('data.receipt_no', $payment['receipt_no']);

        $this->postJson('/api/v1/school/fees/payments', [
            'student_id' => $student->id,
            'fee_structure_id' => $foreignStructure->id,
            'amount_paid' => 100,
            'payment_date' => '2026-12-01',
            'method' => 'cash',
        ])->assertStatus(422);

        $this->postJson('/api/v1/school/fees/payments', [
            'student_id' => $student->id,
            'fee_structure_id' => $structure->id,
            'amount_paid' => 1201,
            'payment_date' => '2026-12-01',
            'method' => 'cash',
        ])->assertStatus(422);
        $this->assertSame(1, FeePayment::query()->where('school_id', $school->id)->count());

        $foreignPayment = FeePayment::create([
            'school_id' => $otherSchool->id,
            'student_id' => $foreignStudent->id,
            'fee_structure_id' => $foreignStructure->id,
            'amount_due' => 500,
            'amount_paid' => 500,
            'payment_date' => '2026-12-01',
            'method' => 'cash',
            'status' => 'paid',
        ]);
        $this->assertNotSame($payment['receipt_no'], $foreignPayment->receipt_no);
        $this->getJson("/api/v1/school/fees/payments/{$foreignPayment->id}")
            ->assertNotFound();
    }

    public function test_fee_payment_collection_requires_the_collect_permission(): void
    {
        $school = $this->school('Fee Permission School');
        $this->authenticateForSchool($school, ['fees.view']);

        $this->postJson('/api/v1/school/fees/payments', [])
            ->assertForbidden();
    }

    public function test_student_and_parent_ledgers_only_include_linked_students(): void
    {
        $school = $this->school('Family Finance School');
        $guardianUser = User::factory()->create(['school_id' => $school->id, 'status' => 'active']);
        $guardianRole = Role::firstOrCreate(['name' => 'parent', 'guard_name' => 'web']);
        $guardianUser->assignRole($guardianRole);
        $studentUser = User::factory()->create(['school_id' => $school->id, 'status' => 'active']);
        $studentRole = Role::firstOrCreate(['name' => 'student', 'guard_name' => 'web']);
        $studentUser->assignRole($studentRole);
        $class = $this->makeClass($school);
        $guardian = Guardian::create([
            'school_id' => $school->id,
            'user_id' => $guardianUser->id,
            'name' => 'Parent',
        ]);
        $linkedStudent = $this->makeStudent($school, $class, [
            'user_id' => $studentUser->id,
            'guardian_id' => $guardian->id,
        ]);
        $unlinkedStudent = $this->makeStudent($school, $class, [
            'first_name' => 'Other',
            'guardian_id' => null,
        ]);
        $category = FeeCategory::create([
            'school_id' => $school->id,
            'name' => 'Tuition',
            'type' => 'tuition',
            'is_active' => true,
        ]);
        $structure = FeeStructure::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'fee_category_id' => $category->id,
            'academic_year' => '2026-2027',
            'amount' => 1000,
            'frequency' => 'monthly',
            'is_active' => true,
        ]);
        foreach ([$linkedStudent, $unlinkedStudent] as $student) {
            FeePayment::create([
                'school_id' => $school->id,
                'student_id' => $student->id,
                'fee_structure_id' => $structure->id,
                'amount_due' => 1000,
                'amount_paid' => 200,
                'discount' => 0,
                'fine' => 0,
                'payment_date' => '2026-12-01',
                'method' => 'cash',
                'status' => 'partial',
            ]);
        }

        Sanctum::actingAs($studentUser, ['mobile:*']);
        $this->getJson('/api/v1/student/fees')
            ->assertOk()
            ->assertJsonPath('data.student.id', $linkedStudent->id)
            ->assertJsonCount(1, 'data.payments');

        Sanctum::actingAs($guardianUser, ['mobile:*']);
        $this->getJson('/api/v1/parent/fees')
            ->assertOk()
            ->assertJsonCount(1, 'data.children')
            ->assertJsonPath('data.children.0.student.id', $linkedStudent->id)
            ->assertJsonCount(1, 'data.children.0.payments');
    }
}
