<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A session only counts as one of the shop's AI chats once the assistant sent its third reply (counted_at). Short
     * chats ("hi", "thanks") stay free. Sessions recorded before this change were already counted when they started.
     */
    public function up(): void
    {
        Schema::table('assistant_chats', function (Blueprint $table) {
            $table->timestamp('counted_at')->nullable()->after('from_credit');
            $table->index(['shop_id', 'counted_at']);
        });

        DB::table('assistant_chats')->update(['counted_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('assistant_chats', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'counted_at']);
            $table->dropColumn('counted_at');
        });
    }
};
