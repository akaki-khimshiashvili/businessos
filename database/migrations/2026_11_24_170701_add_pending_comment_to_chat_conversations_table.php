<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The buyer's latest comment that has not been answered yet: {id, at}. Meta allows one private reply to a comment
     * within 7 days, which is how a buyer who only commented can be answered.
     */
    public function up(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->json('pending_comment')->nullable()->after('last_buyer_message_at');
        });
    }

    public function down(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropColumn('pending_comment');
        });
    }
};
