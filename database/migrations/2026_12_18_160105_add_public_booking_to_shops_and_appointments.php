<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            // The clinic's public booking page lives at /book/{booking_slug}; off until the owner turns it on.
            $table->string('booking_slug', 40)->nullable()->unique();
            $table->boolean('booking_page_enabled')->default(false);
        });

        Schema::table('appointments', function (Blueprint $table) {
            // Only the hash of the patient's link token is kept; the idempotency key makes a repeated submit one visit.
            $table->string('public_token_hash', 64)->nullable()->unique();
            $table->string('idempotency_key', 64)->nullable();
            $table->string('patient_email', 160)->nullable();
            $table->string('patient_locale', 5)->nullable();

            $table->unique(['shop_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropUnique(['shop_id', 'idempotency_key']);
            $table->dropColumn(['public_token_hash', 'idempotency_key', 'patient_email', 'patient_locale']);
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn(['booking_slug', 'booking_page_enabled']);
        });
    }
};
