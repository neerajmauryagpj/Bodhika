<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('classes', function (Blueprint $table) {
            $table->dropUnique('classes_school_name_unique');
            $table->string('active_name')
                ->nullable()
                ->storedAs('CASE WHEN deleted_at IS NULL THEN name ELSE NULL END');
            $table->unique(['school_id', 'active_name'], 'classes_school_active_name_unique');
        });
    }

    public function down(): void
    {
        Schema::table('classes', function (Blueprint $table) {
            $table->dropUnique('classes_school_active_name_unique');
            $table->dropColumn('active_name');
            $table->unique(['school_id', 'name'], 'classes_school_name_unique');
        });
    }
};
