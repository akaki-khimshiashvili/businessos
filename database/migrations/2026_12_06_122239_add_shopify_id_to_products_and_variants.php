<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Shopify's ids of imported products and variants, so a later import (or sync) updates them instead of duplicating.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('shopify_id')->nullable();
            $table->index(['shop_id', 'shopify_id']);
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->string('shopify_id')->nullable();
            $table->index(['shop_id', 'shopify_id']);
        });
    }

    public function down(): void
    {
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'shopify_id']);
            $table->dropColumn('shopify_id');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'shopify_id']);
            $table->dropColumn('shopify_id');
        });
    }
};
