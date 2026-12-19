<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_chats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            // One kept chat per visit; it goes with the visit, and a few days after it (see BookingChat::prunable).
            $table->foreignId('appointment_id')->unique()->constrained()->cascadeOnDelete();
            // The live chat can be deleted from the inbox; the kept copy below stays until the visit is over.
            $table->foreignId('chat_conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel', 20)->default('other');
            $table->string('contact_name', 160)->nullable();
            $table->json('messages');
            $table->timestamps();

            $table->index('shop_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_chats');
    }
};
