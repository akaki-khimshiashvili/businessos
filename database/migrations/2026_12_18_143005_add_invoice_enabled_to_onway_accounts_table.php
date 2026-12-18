<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether Onway bills this account by invoice (null: not checked yet). Cash on delivery needs it, so the courier fee
     * goes to the shop owner and never to the buyer.
     */
    public function up(): void
    {
        Schema::table('onway_accounts', function (Blueprint $table) {
            $table->boolean('invoice_enabled')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('onway_accounts', function (Blueprint $table) {
            $table->dropColumn('invoice_enabled');
        });
    }
};
