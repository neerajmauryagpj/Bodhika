<?php

namespace Tests\Feature;

use App\Models\Coupon;
use App\Models\Hostel;
use App\Models\HostelRoom;
use App\Models\Package;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Shift;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SoftDeletedUniqueValuesTest extends TestCase
{
    use RefreshDatabase;

    public function test_unique_values_can_be_reused_after_soft_deletion_across_modules(): void
    {
        $school = School::create(['name' => 'Reusable School', 'slug' => 'reusable-school']);
        $school->delete();
        School::create(['name' => 'Reusable School', 'slug' => 'reusable-school']);

        $user = User::factory()->create(['email' => 'reusable@example.test']);
        $user->delete();
        User::factory()->create(['email' => 'reusable@example.test']);

        $school = School::query()->where('slug', 'reusable-school')->firstOrFail();
        $class = SchoolClass::create(['school_id' => $school->id, 'name' => 'Reusable Class']);

        $section = Section::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'A',
        ]);
        $section->delete();
        Section::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'A',
        ]);

        $subject = Subject::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'Science',
            'code' => 'SCI',
        ]);
        $subject->delete();
        Subject::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'Science',
            'code' => 'SCI',
        ]);

        $shift = Shift::create([
            'school_id' => $school->id,
            'name' => 'Morning',
            'start_time' => '08:00',
            'end_time' => '12:00',
        ]);
        $shift->delete();
        Shift::create([
            'school_id' => $school->id,
            'name' => 'Morning',
            'start_time' => '08:00',
            'end_time' => '12:00',
        ]);

        $hostel = Hostel::create([
            'school_id' => $school->id,
            'name' => 'Reusable Hostel',
        ]);
        $room = HostelRoom::create([
            'school_id' => $school->id,
            'hostel_id' => $hostel->id,
            'room_no' => '101',
        ]);
        $room->delete();
        HostelRoom::create([
            'school_id' => $school->id,
            'hostel_id' => $hostel->id,
            'room_no' => '101',
        ]);

        $coupon = Coupon::create(['code' => 'REUSE10', 'value' => 10]);
        $coupon->delete();
        Coupon::create(['code' => 'REUSE10', 'value' => 10]);

        $package = Package::create(['name' => 'Reusable Package', 'slug' => 'reusable-package']);
        $package->delete();
        Package::create(['name' => 'Reusable Package', 'slug' => 'reusable-package']);

        $this->assertSame(1, School::query()->where('slug', 'reusable-school')->count());
        $this->assertSame(1, User::query()->where('email', 'reusable@example.test')->count());
        $this->assertSame(1, Section::query()->where('class_id', $class->id)->where('name', 'A')->count());
        $this->assertSame(1, Subject::query()->where('class_id', $class->id)->where('code', 'SCI')->count());
        $this->assertSame(1, Shift::query()->where('school_id', $school->id)->where('name', 'Morning')->count());
        $this->assertSame(1, HostelRoom::query()->where('hostel_id', $hostel->id)->where('room_no', '101')->count());
        $this->assertSame(1, Coupon::query()->where('code', 'REUSE10')->count());
        $this->assertSame(1, Package::query()->where('slug', 'reusable-package')->count());
    }
}
