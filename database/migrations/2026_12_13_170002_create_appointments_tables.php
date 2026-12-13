<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A doctor away (doctor_id), or the whole clinic closed (null).
        Schema::create('time_off', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('doctor_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('reason', 20);
            $table->string('note', 200)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'starts_at']);
            $table->index(['doctor_id', 'starts_at']);
        });

        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('doctor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->nullable()->constrained()->nullOnDelete();
            $table->string('service_name', 160)->nullable();
            $table->unsignedInteger('price')->nullable();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('patient_name', 120);
            $table->string('patient_phone', 20)->nullable();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('status', 20);
            $table->string('source', 20);
            $table->foreignId('chat_conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note', 1000)->nullable();
            $table->string('attention', 30)->nullable();
            // Booked on purpose outside the hours (force): not flagged for that again.
            $table->boolean('is_forced')->default(false);
            $table->foreignId('original_doctor_id')->nullable()->constrained('doctors')->nullOnDelete();
            $table->string('cancel_reason', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'starts_at']);
            $table->index(['doctor_id', 'starts_at']);
            $table->index(['shop_id', 'patient_phone']);
            $table->index('customer_id');
            $table->index('service_id');
            $table->index('chat_conversation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointments');
        Schema::dropIfExists('time_off');
    }
};
