<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A doctor's own booking preferences (null: the clinic's rule applies) and whether their hours are the clinic's.
     * Doctors that already have weekly rows are left as they are: own rows keep winning until the flag says otherwise.
     */
    public function up(): void
    {
        Schema::table('doctors', function (Blueprint $table) {
            $table->unsignedSmallInteger('slot_step_minutes')->nullable()->after('daily_limit');
            $table->unsignedSmallInteger('buffer_minutes')->nullable()->after('slot_step_minutes');
            $table->unsignedInteger('min_notice_minutes')->nullable()->after('buffer_minutes');
            $table->unsignedSmallInteger('days_ahead')->nullable()->after('min_notice_minutes');
            $table->boolean('uses_clinic_hours')->default(true)->after('days_ahead');
        });
    }

    public function down(): void
    {
        Schema::table('doctors', function (Blueprint $table) {
            $table->dropColumn(['slot_step_minutes', 'buffer_minutes', 'min_notice_minutes', 'days_ahead', 'uses_clinic_hours']);
        });
    }
};
