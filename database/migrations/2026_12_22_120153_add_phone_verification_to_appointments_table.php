<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            // A booking made on the website waits (status pending) until the patient enters the code texted to their number.
            // verification_expires_at is set only while it waits: the slot is held until then, and the visit is cancelled after it.
            $table->timestamp('phone_verified_at')->nullable();
            $table->string('verification_code_hash', 255)->nullable();
            $table->timestamp('verification_expires_at')->nullable();
            $table->unsignedTinyInteger('verification_attempts')->default(0);
            $table->unsignedTinyInteger('verification_resends')->default(0);
            $table->timestamp('verification_sent_at')->nullable();

            $table->index('verification_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex(['verification_expires_at']);
            $table->dropColumn(['phone_verified_at', 'verification_code_hash', 'verification_expires_at', 'verification_attempts', 'verification_resends', 'verification_sent_at']);
        });
    }
};
