<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A clinic's services (what a shop's products are to it): name, price and how long a visit takes.
     */
    public function up(): void
    {
        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('category', 60)->nullable();
            $table->text('description')->nullable();
            // Minor units (tetri / cents), like product prices; null: price on request.
            $table->unsignedInteger('price')->nullable();
            $table->boolean('price_from')->default(false);
            $table->unsignedSmallInteger('duration_minutes')->default(30);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['shop_id', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('services');
    }
};
