<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Chats that stayed attached to an account after another shop took it over: the same person could not write to the
     * new shop. They stay readable in their own shop, as after disconnecting (ChannelConnection does this itself now).
     */
    public function up(): void
    {
        DB::statement('update chat_conversations set channel_connection_id = null from channel_connections
            where channel_connections.id = chat_conversations.channel_connection_id and channel_connections.shop_id <> chat_conversations.shop_id');
    }

    /** Which chats were detached is not kept: there is nothing to put back. */
    public function down(): void {}
};
