<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether the buyer was asked if they want a reminder (and what they said), and when the "it is back" round for
     * them ran (the assistant tried to write, the team heard about the rest).
     */
    public function up(): void
    {
        Schema::table('stock_requests', function (Blueprint $table) {
            $table->timestamp('offered_at')->nullable()->after('customer_id');
            // null: not answered (or not asked); true: yes; false: no thanks.
            $table->boolean('wants_reminder')->nullable()->after('offered_at');
            $table->timestamp('checked_at')->nullable()->after('restocked_at');
        });
    }

    public function down(): void
    {
        Schema::table('stock_requests', function (Blueprint $table) {
            $table->dropColumn(['offered_at', 'wants_reminder', 'checked_at']);
        });
    }
};
