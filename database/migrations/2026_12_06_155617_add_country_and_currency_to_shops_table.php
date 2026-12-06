<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Where a shop sells from: its country (ISO 3166 alpha-2), the currency its prices, orders and plan are in, and its
     * time zone. Every shop made before this is in Georgia, sells in lari and runs on Tbilisi time.
     */
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->string('country', 2)->default('GE');
            $table->string('currency', 3)->default('GEL');
            $table->string('timezone', 64)->default('Asia/Tbilisi');
        });

        // The currency a paid plan is charged in, fixed at checkout so renewals keep charging the same.
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->string('currency', 3)->default('GEL');
        });
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn(['country', 'currency', 'timezone']);
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn('currency');
        });
    }
};
