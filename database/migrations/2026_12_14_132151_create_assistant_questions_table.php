<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Buyers' questions the AI assistant could not answer, waiting for the owner.
        Schema::create('assistant_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('chat_conversation_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->text('question');
            $table->timestamp('created_at')->nullable();

            $table->index(['shop_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_questions');
    }
};
