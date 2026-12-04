<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The advice's one-line diagnosis: where the shop loses the most sales right now (the AI writes it; rules do not).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_advice', function (Blueprint $table) {
            $table->text('summary')->nullable()->after('items');
        });
    }

    public function down(): void
    {
        Schema::table('shop_advice', function (Blueprint $table) {
            $table->dropColumn('summary');
        });
    }
};
