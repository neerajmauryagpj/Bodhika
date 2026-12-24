<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('classes', function (Blueprint $table) {
            $table->unique(['school_id', 'name'], 'classes_school_name_unique');
        });

        Schema::table('sections', function (Blueprint $table) {
            $table->unique(['class_id', 'name'], 'sections_class_name_unique');
        });

        Schema::table('subjects', function (Blueprint $table) {
            $table->unique(['class_id', 'name'], 'subjects_class_name_unique');
            $table->unique(['class_id', 'code'], 'subjects_class_code_unique');
        });

        Schema::table('shifts', function (Blueprint $table) {
            $table->unique(['school_id', 'name'], 'shifts_school_name_unique');
        });

        Schema::table('holidays', function (Blueprint $table) {
            $table->unique(['school_id', 'date'], 'holidays_school_date_unique');
        });
    }

    public function down(): void
    {
        Schema::table('classes', fn (Blueprint $table) => $table->dropUnique('classes_school_name_unique'));
        Schema::table('sections', fn (Blueprint $table) => $table->dropUnique('sections_class_name_unique'));
        Schema::table('subjects', function (Blueprint $table) {
            $table->dropUnique('subjects_class_name_unique');
            $table->dropUnique('subjects_class_code_unique');
        });
        Schema::table('shifts', fn (Blueprint $table) => $table->dropUnique('shifts_school_name_unique'));
        Schema::table('holidays', fn (Blueprint $table) => $table->dropUnique('holidays_school_date_unique'));
    }
};
