<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How often each product was opened on the shop's website, one row per product per day (no visitor data).
     */
    public function up(): void
    {
        Schema::create('product_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->date('viewed_on');
            $table->unsignedInteger('views')->default(0);

            $table->unique(['product_id', 'viewed_on']);
            $table->index(['shop_id', 'viewed_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_views');
    }
};
