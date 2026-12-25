<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->replaceUniqueWithActiveKey(
            'sections',
            'sections_class_name_unique',
            'active_name',
            'CASE WHEN deleted_at IS NULL THEN name ELSE NULL END',
            ['class_id', 'active_name'],
            'sections_class_active_name_unique'
        );

        $this->replaceUniqueWithActiveKey(
            'subjects',
            'subjects_class_name_unique',
            'active_name',
            'CASE WHEN deleted_at IS NULL THEN name ELSE NULL END',
            ['class_id', 'active_name'],
            'subjects_class_active_name_unique'
        );
        $this->replaceUniqueWithActiveKey(
            'subjects',
            'subjects_class_code_unique',
            'active_code',
            'CASE WHEN deleted_at IS NULL THEN code ELSE NULL END',
            ['class_id', 'active_code'],
            'subjects_class_active_code_unique'
        );

        $this->replaceUniqueWithActiveKey(
            'shifts',
            'shifts_school_name_unique',
            'active_name',
            'CASE WHEN deleted_at IS NULL THEN name ELSE NULL END',
            ['school_id', 'active_name'],
            'shifts_school_active_name_unique'
        );

        if (! Schema::hasIndex('hostel_rooms', 'hostel_rooms_hostel_id_index')) {
            Schema::table('hostel_rooms', function (Blueprint $table) {
                $table->index('hostel_id', 'hostel_rooms_hostel_id_index');
            });
        }
        $this->replaceUniqueWithActiveKey(
            'hostel_rooms',
            'hostel_rooms_hostel_id_room_no_unique',
            'active_room_no',
            'CASE WHEN deleted_at IS NULL THEN room_no ELSE NULL END',
            ['hostel_id', 'active_room_no'],
            'hostel_rooms_hostel_active_room_unique',
            20
        );

        $this->replaceUniqueWithActiveKey(
            'users',
            'users_email_unique',
            'active_email',
            'CASE WHEN deleted_at IS NULL THEN email ELSE NULL END',
            ['active_email'],
            'users_active_email_unique'
        );

        $this->replaceUniqueWithActiveKey(
            'schools',
            'schools_slug_unique',
            'active_slug',
            'CASE WHEN deleted_at IS NULL THEN slug ELSE NULL END',
            ['active_slug'],
            'schools_active_slug_unique'
        );

        $this->replaceUniqueWithActiveKey(
            'coupons',
            'coupons_code_unique',
            'active_code',
            'CASE WHEN deleted_at IS NULL THEN code ELSE NULL END',
            ['active_code'],
            'coupons_active_code_unique',
            50
        );

        $this->replaceUniqueWithActiveKey(
            'packages',
            'packages_slug_unique',
            'active_slug',
            'CASE WHEN deleted_at IS NULL THEN slug ELSE NULL END',
            ['active_slug'],
            'packages_active_slug_unique',
            100
        );
    }

    public function down(): void
    {
        $this->restoreUnique('sections', 'sections_class_active_name_unique', 'active_name', ['class_id', 'name'], 'sections_class_name_unique');
        $this->restoreUnique('subjects', 'subjects_class_active_name_unique', 'active_name', ['class_id', 'name'], 'subjects_class_name_unique');
        $this->restoreUnique('subjects', 'subjects_class_active_code_unique', 'active_code', ['class_id', 'code'], 'subjects_class_code_unique');
        $this->restoreUnique('shifts', 'shifts_school_active_name_unique', 'active_name', ['school_id', 'name'], 'shifts_school_name_unique');
        $this->restoreUnique('hostel_rooms', 'hostel_rooms_hostel_active_room_unique', 'active_room_no', ['hostel_id', 'room_no'], 'hostel_rooms_hostel_id_room_no_unique');
        $this->restoreUnique('users', 'users_active_email_unique', 'active_email', ['email'], 'users_email_unique');
        $this->restoreUnique('schools', 'schools_active_slug_unique', 'active_slug', ['slug'], 'schools_slug_unique');
        $this->restoreUnique('coupons', 'coupons_active_code_unique', 'active_code', ['code'], 'coupons_code_unique');
        $this->restoreUnique('packages', 'packages_active_slug_unique', 'active_slug', ['slug'], 'packages_slug_unique');

        if (Schema::hasIndex('hostel_rooms', 'hostel_rooms_hostel_id_index')) {
            Schema::table('hostel_rooms', function (Blueprint $table) {
                $table->dropIndex('hostel_rooms_hostel_id_index');
            });
        }
    }

    private function replaceUniqueWithActiveKey(
        string $tableName,
        string $oldIndex,
        string $activeColumn,
        string $expression,
        array $activeIndexColumns,
        string $activeIndex,
        ?int $length = null
    ): void {
        if (! Schema::hasColumn($tableName, $activeColumn)) {
            Schema::table($tableName, function (Blueprint $table) use ($activeColumn, $expression, $length) {
                $column = $length === null
                    ? $table->string($activeColumn)
                    : $table->string($activeColumn, $length);
                $column->nullable()->storedAs($expression);
            });
        }

        if (Schema::hasIndex($tableName, $oldIndex, 'unique')) {
            Schema::table($tableName, function (Blueprint $table) use ($oldIndex) {
                $table->dropUnique($oldIndex);
            });
        }

        if (! Schema::hasIndex($tableName, $activeIndex, 'unique')) {
            Schema::table($tableName, function (Blueprint $table) use ($activeIndexColumns, $activeIndex) {
                $table->unique($activeIndexColumns, $activeIndex);
            });
        }
    }

    private function restoreUnique(
        string $tableName,
        string $activeIndex,
        string $activeColumn,
        array $oldIndexColumns,
        string $oldIndex
    ): void {
        if (Schema::hasIndex($tableName, $activeIndex, 'unique')) {
            Schema::table($tableName, function (Blueprint $table) use ($activeIndex) {
                $table->dropUnique($activeIndex);
            });
        }

        if (Schema::hasColumn($tableName, $activeColumn)) {
            Schema::table($tableName, function (Blueprint $table) use ($activeColumn) {
                $table->dropColumn($activeColumn);
            });
        }

        if (! Schema::hasIndex($tableName, $oldIndex, 'unique')) {
            Schema::table($tableName, function (Blueprint $table) use ($oldIndexColumns, $oldIndex) {
                $table->unique($oldIndexColumns, $oldIndex);
            });
        }
    }
};
