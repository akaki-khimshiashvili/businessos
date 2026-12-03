<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the waiting buyer was told the item is back, and by whom (null: the AI assistant wrote to them by itself).
     */
    public function up(): void
    {
        Schema::table('stock_requests', function (Blueprint $table) {
            $table->timestamp('told_at')->nullable()->after('restocked_at');
            $table->foreignId('told_by')->nullable()->after('told_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('told_by');
            $table->dropColumn('told_at');
        });
    }
};
