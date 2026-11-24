<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Imported chats are the real Messenger / Instagram thread: one per buyer per connected account,
     * kept going over time. A new request after the chat was handled starts at `request_from`.
     */
    public function up(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->foreignId('channel_connection_id')->nullable()->after('created_by')->constrained()->nullOnDelete();
            /* The buyer's id on that account (Facebook PSID / Instagram-scoped id). */
            $table->string('external_thread_id', 64)->nullable()->after('channel_connection_id');
            /* Index of the first message of the current request; earlier messages are history. */
            $table->unsignedInteger('request_from')->default(0)->after('messages');
            $table->timestamp('request_started_at')->nullable()->after('request_from');
            $table->timestamp('last_message_at')->nullable()->after('request_started_at');
            /* Meta allows replies through the API for 24 hours after the buyer's last message. */
            $table->timestamp('last_buyer_message_at')->nullable()->after('last_message_at');

            $table->unique(['channel_connection_id', 'external_thread_id']);
            $table->index(['shop_id', 'last_message_at']);
        });

        DB::table('chat_conversations')->update([
            'last_message_at' => DB::raw('created_at'),
            'request_started_at' => DB::raw('created_at'),
        ]);
    }

    public function down(): void
    {
        Schema::table('chat_conversations', function (Blueprint $table) {
            $table->dropUnique(['channel_connection_id', 'external_thread_id']);
            $table->dropIndex(['shop_id', 'last_message_at']);
            $table->dropConstrainedForeignId('channel_connection_id');
            $table->dropColumn(['external_thread_id', 'request_from', 'request_started_at', 'last_message_at', 'last_buyer_message_at']);
        });
    }
};
