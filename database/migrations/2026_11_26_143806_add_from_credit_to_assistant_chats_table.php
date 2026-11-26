<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether an AI chat was paid from the shop's extra chats (which never expire) instead of the plan's monthly ones.
     */
    public function up(): void
    {
        Schema::table('assistant_chats', function (Blueprint $table) {
            $table->boolean('from_credit')->default(false)->after('session_from');
        });
    }

    public function down(): void
    {
        Schema::table('assistant_chats', function (Blueprint $table) {
            $table->dropColumn('from_credit');
        });
    }
};
