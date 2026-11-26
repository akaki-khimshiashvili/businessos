<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One chat session the AI assistant took on (from the buyer's first message until the team presses "Finished").
     * Counted against the shop's monthly allowance of AI chats.
     */
    public function up(): void
    {
        Schema::create('assistant_chats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('chat_conversation_id')->constrained()->cascadeOnDelete();
            /* Where the session starts in the conversation's messages (its request_from): one row per session. */
            $table->unsignedInteger('session_from');
            $table->timestamp('created_at');

            $table->unique(['chat_conversation_id', 'session_from']);
            $table->index(['shop_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_chats');
    }
};
