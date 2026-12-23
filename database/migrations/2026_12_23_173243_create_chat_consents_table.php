<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A clinic's patient agrees (or not) before the AI assistant reads their messages. The chat holds the current answer;
     * chat_consents keeps every answer with the exact question, as proof that outlives the chat's deleted messages.
     */
    public function up(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->string('ai_consent', 12)->nullable();
            $table->timestamp('ai_consent_at')->nullable();
            $table->string('ai_consent_version', 20)->nullable();
        });

        Schema::create('chat_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('chat_conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('answer', 12);
            $table->string('reply', 160);
            $table->text('question')->nullable();
            $table->string('version', 20);
            $table->timestamp('created_at')->nullable();

            $table->index(['shop_id', 'created_at']);
            $table->index('chat_conversation_id');
            $table->index('customer_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_consents');

        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropColumn(['ai_consent', 'ai_consent_at', 'ai_consent_version']);
        });
    }
};
