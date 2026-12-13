<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A post can show several products: several in one photo, or different ones across the photos of a carousel. The
     * owner picks them photo by photo. account_posts.product_id stays the first of them.
     */
    public function up(): void
    {
        Schema::create('account_post_product', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_post_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            // Which of the post's photos shows it, counted from 0.
            $table->unsignedTinyInteger('photo')->default(0);

            $table->unique(['account_post_id', 'product_id', 'photo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_post_product');
    }
};
