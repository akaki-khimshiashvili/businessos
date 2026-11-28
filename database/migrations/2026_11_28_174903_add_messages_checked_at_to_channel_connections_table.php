<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the app last asked Meta for a connected account's new messages (the check that catches what webhooks miss).
     */
    public function up(): void
    {
        Schema::table('channel_connections', function (Blueprint $table) {
            $table->timestamp('messages_checked_at')->nullable()->after('last_error');
        });
    }

    public function down(): void
    {
        Schema::table('channel_connections', function (Blueprint $table) {
            $table->dropColumn('messages_checked_at');
        });
    }
};
