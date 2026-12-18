<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What patients and the AI assistant may be told about a doctor, and what a doctor charges for a service (null: the
     * service's own price) with a short note.
     */
    public function up(): void
    {
        Schema::table('doctors', function (Blueprint $table) {
            $table->text('bio')->nullable()->after('specialty');
            $table->json('languages')->nullable()->after('bio');
            $table->unsignedTinyInteger('experience_years')->nullable()->after('languages');
            $table->string('photo_path')->nullable()->after('experience_years');
            $table->boolean('show_on_booking_page')->default(true)->after('photo_path');
        });

        Schema::table('doctor_service', function (Blueprint $table) {
            $table->unsignedInteger('price')->nullable()->after('duration_minutes');
            $table->string('note', 200)->nullable()->after('price');
        });
    }

    public function down(): void
    {
        Schema::table('doctor_service', function (Blueprint $table) {
            $table->dropColumn(['price', 'note']);
        });

        Schema::table('doctors', function (Blueprint $table) {
            $table->dropColumn(['bio', 'languages', 'experience_years', 'photo_path', 'show_on_booking_page']);
        });
    }
};
