<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The shop's blacklist: people the AI assistant never answers (their chats wait for the team), flagged wherever they
     * show up. Buyers already blocked from AI replies in a chat join it.
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->timestamp('blacklisted_at')->nullable()->after('refused_count');
            $table->string('blacklist_reason', 300)->nullable()->after('blacklisted_at');
            $table->foreignId('blacklisted_by')->nullable()->after('blacklist_reason')->constrained('users')->nullOnDelete();

            $table->index(['shop_id', 'blacklisted_at']);
        });

        // Buyers someone already blocked from AI replies in a chat.
        DB::table('customers')
            ->whereIn('id', DB::table('chat_conversations')->whereNotNull('ai_blocked_at')->whereNotNull('customer_id')->select('customer_id'))
            ->update(['blacklisted_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'blacklisted_at']);
            $table->dropConstrainedForeignId('blacklisted_by');
            $table->dropColumn(['blacklisted_at', 'blacklist_reason']);
        });
    }
};
