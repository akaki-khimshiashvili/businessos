<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When a quiet chat's messages were deleted. The row stays, empty and out of the inbox, for the statistics and for
     * what must outlive the words (blocked from AI, a wanted reminder, the ad an order came from).
     */
    public function up(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->timestamp('words_deleted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropColumn('words_deleted_at');
        });
    }
};
