<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Two-way sync: the Shopify location stock is adjusted at, when the store was last checked, and what each variant
     * still has to tell Shopify (stock changes made here that have not been sent yet).
     */
    public function up(): void
    {
        Schema::table('shopify_stores', function (Blueprint $table) {
            $table->string('location_id')->nullable()->after('import_done');
            $table->timestamp('polled_at')->nullable()->after('location_id');
            $table->timestamp('stock_checked_at')->nullable()->after('polled_at');
            $table->boolean('push_new_products')->default(true)->after('stock_checked_at');
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->string('shopify_inventory_item_id')->nullable()->after('shopify_id');
            $table->integer('shopify_pending_delta')->default(0)->after('shopify_inventory_item_id');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('shopify_image_path')->nullable()->after('shopify_id');
        });
    }

    public function down(): void
    {
        Schema::table('shopify_stores', function (Blueprint $table) {
            $table->dropColumn(['location_id', 'polled_at', 'stock_checked_at', 'push_new_products']);
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropColumn(['shopify_inventory_item_id', 'shopify_pending_delta']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('shopify_image_path');
        });
    }
};
