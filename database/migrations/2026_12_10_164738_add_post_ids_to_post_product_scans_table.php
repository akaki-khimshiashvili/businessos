<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('post_product_scans', function (Blueprint $table) {
            // The posts the owner chose to read; null reads the account's latest posts.
            $table->json('post_ids')->nullable()->after('channel_connection_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('post_product_scans', function (Blueprint $table) {
            $table->dropColumn('post_ids');
        });
    }
};
