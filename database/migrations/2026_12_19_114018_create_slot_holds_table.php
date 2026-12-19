<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('slot_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('doctor_id')->constrained()->cascadeOnDelete();
            // Whose hold it is: nobody else can book, or be offered, the time while it lasts.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // What the holder is doing with it ("new", "edit:12", "move:12"): one hold per task, so a new pick replaces the old.
            $table->string('ref', 40);
            $table->foreignId('appointment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->unique(['shop_id', 'user_id', 'ref']);
            $table->index(['shop_id', 'doctor_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('slot_holds');
    }
};
