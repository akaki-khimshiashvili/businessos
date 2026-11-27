<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * - ai_replies: answers the assistant sent in the current chat session (reset when a new request starts). Decides
     *   when the session counts as an AI chat and when it goes to "Might need help".
     * - review_cleared: the owner looked at a long AI chat and let the assistant carry on ("Looks fine").
     * - ai_blocked_at / ai_blocked_by: the owner blocked this buyer from AI replies; only people answer them.
     */
    public function up(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->unsignedSmallInteger('ai_replies')->default(0)->after('handoff_at');
            $table->boolean('review_cleared')->default(false)->after('ai_replies');
            $table->timestamp('ai_blocked_at')->nullable()->after('review_cleared');
            $table->foreignId('ai_blocked_by')->nullable()->after('ai_blocked_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ai_blocked_by');
            $table->dropColumn(['ai_replies', 'review_cleared', 'ai_blocked_at']);
        });
    }
};
