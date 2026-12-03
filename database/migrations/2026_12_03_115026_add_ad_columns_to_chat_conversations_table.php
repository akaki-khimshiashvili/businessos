<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The ad a buyer tapped to start writing (Meta sends its id with the first message), so chats and orders can be
     * traced back to the ad that brought them.
     */
    public function up(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->string('ad_external_id', 64)->nullable();
            $table->timestamp('ad_started_at')->nullable();
            $table->index(['shop_id', 'ad_external_id']);
        });
    }

    public function down(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'ad_external_id']);
            $table->dropColumn(['ad_external_id', 'ad_started_at']);
        });
    }
};
