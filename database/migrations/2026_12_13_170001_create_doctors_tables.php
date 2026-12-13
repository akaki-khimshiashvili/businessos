<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A clinic's doctors, what each one does and when they work. A doctor can exist without a login.
     */
    public function up(): void
    {
        Schema::create('doctors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 120);
            $table->string('specialty', 120)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('color', 20);
            $table->boolean('is_active')->default(true);
            $table->boolean('accepts_bookings')->default(true);
            $table->unsignedSmallInteger('daily_limit')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('doctor_service', function (Blueprint $table) {
            $table->foreignId('doctor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('duration_minutes')->nullable();

            $table->primary(['doctor_id', 'service_id']);
            $table->index('service_id');
        });

        // Weekly hours, on the clinic's clock. Several rows a day: breaks and split shifts.
        Schema::create('doctor_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doctor_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday'); // 1 (Monday) to 7
            $table->string('starts_at', 5);
            $table->string('ends_at', 5);

            $table->index(['doctor_id', 'weekday']);
        });

        // One-off hours: any row for a date replaces that date's weekly hours.
        Schema::create('doctor_date_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doctor_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('starts_at', 5);
            $table->string('ends_at', 5);

            $table->index(['doctor_id', 'date']);
        });

        Schema::table('invites', function (Blueprint $table) {
            $table->foreignId('doctor_id')->nullable()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('invites', function (Blueprint $table) {
            $table->dropConstrainedForeignId('doctor_id');
        });
        Schema::dropIfExists('doctor_date_hours');
        Schema::dropIfExists('doctor_hours');
        Schema::dropIfExists('doctor_service');
        Schema::dropIfExists('doctors');
    }
};
