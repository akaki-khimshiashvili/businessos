<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many times the AI wrote the shop's advice this month (ShopAdvisor allows a few per month).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_advice', function (Blueprint $table) {
            $table->string('ai_month', 7)->nullable()->after('generated_at');
            $table->unsignedSmallInteger('ai_used')->default(0)->after('ai_month');
        });
    }

    public function down(): void
    {
        Schema::table('shop_advice', function (Blueprint $table) {
            $table->dropColumn(['ai_month', 'ai_used']);
        });
    }
};
