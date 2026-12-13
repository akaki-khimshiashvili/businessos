<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether the business is an online shop or a clinic (see App\Enums\BusinessType). Everyone signed up so far is a shop.
     */
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->string('business_type', 20)->default('shop');
        });
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn('business_type');
        });
    }
};
