<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How a Shopify order reaches the buyer: the shipping option they chose at checkout ("Express", "Local pickup"),
     * whether they collect it themselves, and the outside fulfillment service (a warehouse app) that ships it, if any.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('shipping_method', 120)->nullable()->after('shopify_synced_status');
            $table->boolean('is_pickup')->default(false)->after('shipping_method');
            $table->boolean('fulfilled_elsewhere')->default(false)->after('is_pickup');
            $table->string('fulfillment_service', 120)->nullable()->after('fulfilled_elsewhere');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['shipping_method', 'is_pickup', 'fulfilled_elsewhere', 'fulfillment_service']);
        });
    }
};
