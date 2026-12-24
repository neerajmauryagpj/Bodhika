<?php

namespace Tests\Feature\Api;

use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Payroll;
use App\Models\SalaryStructure;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class HrOperationsApiControllerTest extends TestCase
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

    public function test_leave_type_crud_and_school_scope(): void
    {
        $school = $this->school('Leave School');
        $otherSchool = $this->school('Foreign Leave School');
        $this->authenticateForSchool($school, [
            'leave.view',
            'leave.apply',
            'leave.approve',
        ]);

        $created = $this->postJson('/api/v1/school/leave-types', [
            'name' => 'Annual Leave',
            'max_days_per_year' => 20,
            'is_paid' => true,
            'description' => 'Annual employee leave',
            'is_active' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Annual Leave')
            ->json('data');

        $this->putJson("/api/v1/school/leave-types/{$created['id']}", [
            'name' => 'Annual Vacation',
            'max_days_per_year' => 18,
            'is_paid' => true,
            'is_active' => true,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Annual Vacation');

        LeaveType::create([
            'school_id' => $otherSchool->id,
            'name' => 'Foreign Leave',
            'max_days_per_year' => 10,
        ]);

        $this->getJson('/api/v1/school/leave-types')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Annual Vacation');
        $this->getJson('/api/v1/school/leave-types?active=true')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Annual Vacation');

        $this->deleteJson("/api/v1/school/leave-types/{$created['id']}")
            ->assertOk();
    }

    public function test_leave_request_validates_overlap_balance_and_approval(): void
    {
        $school = $this->school('Leave Workflow School');
        $admin = $this->authenticateForSchool($school, [
            'leave.view',
            'leave.apply',
            'leave.approve',
        ]);
        $staff = Staff::create([
            'school_id' => $school->id,
            'user_id' => $admin->id,
            'first_name' => 'Taylor',
            'gender' => 'other',
            'status' => 'active',
        ]);
        $type = LeaveType::create([
            'school_id' => $school->id,
            'name' => 'Casual',
            'max_days_per_year' => 5,
            'is_paid' => true,
            'is_active' => true,
        ]);

        $leave = $this->postJson('/api/v1/school/leaves', [
            'staff_id' => $staff->id,
            'leave_type_id' => $type->id,
            'start_date' => '2026-12-28',
            'end_date' => '2026-12-29',
            'reason' => 'Appointment',
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->json('data');

        $this->postJson('/api/v1/school/leaves', [
            'staff_id' => $staff->id,
            'leave_type_id' => $type->id,
            'start_date' => '2026-12-29',
            'end_date' => '2026-12-30',
        ])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'This leave overlaps an existing pending or approved leave request.']);

        $this->putJson("/api/v1/school/leaves/{$leave['id']}/approve", [
            'action' => 'approved',
            'approval_note' => 'Approved for appointment',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        LeaveRequest::whereKey($leave['id'])->update(['status' => 'approved']);

        $this->postJson('/api/v1/school/leaves', [
            'staff_id' => $staff->id,
            'leave_type_id' => $type->id,
            'start_date' => '2026-12-30',
            'end_date' => '2027-01-05',
        ])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'This request exceeds the leave type annual balance.']);
    }

    public function test_payroll_generation_uses_existing_salary_structure(): void
    {
        $school = $this->school('Payroll School');
        $this->authenticateForSchool($school, [
            'payroll.view',
            'payroll.generate',
            'payslip.download',
        ]);
        $staff = Staff::create([
            'school_id' => $school->id,
            'first_name' => 'Morgan',
            'gender' => 'other',
            'status' => 'active',
        ]);
        SalaryStructure::create([
            'school_id' => $school->id,
            'staff_id' => $staff->id,
            'basic_salary' => 30000,
            'allowances' => [['label' => 'House Rent', 'amount' => 5000]],
            'deductions' => [['label' => 'Tax', 'amount' => 2000]],
            'is_active' => true,
        ]);

        $this->postJson('/api/v1/school/payroll/generate', [
            'month_year' => '2026-12',
            'working_days' => 26,
        ])
            ->assertOk()
            ->assertJsonPath('data.generated_count', 1);

        $payroll = Payroll::query()->where('school_id', $school->id)->firstOrFail();
        $this->assertSame('generated', $payroll->status);
        $this->assertEquals(30000, (float) $payroll->basic_salary);
        $this->assertEquals(33000, (float) $payroll->net_salary);

        $this->putJson("/api/v1/school/payroll/{$payroll->id}/paid")
            ->assertOk()
            ->assertJsonPath('data.status', 'paid');

        $this->getJson('/api/v1/school/payroll')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'paid')
            ->assertJsonPath('stats.paid_count', 1);
    }
}
