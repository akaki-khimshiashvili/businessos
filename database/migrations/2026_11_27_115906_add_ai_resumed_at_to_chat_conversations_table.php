<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When someone from the team handed the chat back to the assistant ("Let AI answer"). The team's messages and the
     * assistant's replies before it no longer keep the assistant quiet or count towards its reply limits.
     */
    public function up(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->timestamp('ai_resumed_at')->nullable()->after('ai_blocked_by');
        });
    }

    public function down(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropColumn('ai_resumed_at');
        });
    }
};
