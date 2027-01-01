<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which person from the team is answering a chat, so two of them never write to the same buyer at once.
     */
    public function up(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->foreignId('claimed_by')->nullable()->after('handoff_at')->constrained('users')->nullOnDelete();
            /* When they took it or last wrote in it: a claim nobody uses lapses (config businessos.chats.claim_hours). */
            $table->timestamp('claimed_at')->nullable()->after('claimed_by');

            $table->index(['shop_id', 'claimed_by']);
        });
    }

    public function down(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'claimed_by']);
            $table->dropConstrainedForeignId('claimed_by');
            $table->dropColumn('claimed_at');
        });
    }
};
