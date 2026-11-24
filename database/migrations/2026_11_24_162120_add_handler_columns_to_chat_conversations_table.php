<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who is answering an imported chat right now: the AI assistant, or a person after a handoff.
     */
    public function up(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->string('handler', 8)->default('ai')->after('status');
            /* Why the chat went to a person (asked for one, order ready, return, AI unsure, taken over). Null: nobody asked. */
            $table->string('handoff_reason', 16)->nullable()->after('handler');
            $table->timestamp('handoff_at')->nullable()->after('handoff_reason');
        });
    }

    public function down(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropColumn(['handler', 'handoff_reason', 'handoff_at']);
        });
    }
};
