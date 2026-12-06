<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Orders placed in Shopify (its id, its "#1001" name, and the last state taken from or sent to Shopify), when the
     * last 60 days of orders were brought in, the store's public address, and the handle of a product's Shopify page.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('shopify_id')->nullable()->after('chat_conversation_id');
            $table->string('shopify_name', 40)->nullable()->after('shopify_id');
            $table->string('shopify_synced_status', 16)->nullable()->after('shopify_name');
            $table->unique(['shop_id', 'shopify_id']);
        });

        Schema::table('shopify_stores', function (Blueprint $table) {
            $table->timestamp('orders_imported_at')->nullable()->after('push_new_products');
            $table->string('storefront_url')->nullable()->after('orders_imported_at');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('shopify_handle')->nullable()->after('shopify_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['shop_id', 'shopify_id']);
            $table->dropColumn(['shopify_id', 'shopify_name', 'shopify_synced_status']);
        });

        Schema::table('shopify_stores', function (Blueprint $table) {
            $table->dropColumn(['orders_imported_at', 'storefront_url']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('shopify_handle');
        });
    }
};
