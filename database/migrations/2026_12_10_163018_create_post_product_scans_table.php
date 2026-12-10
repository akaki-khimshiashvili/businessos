<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * "Set up a store from your posts": a read of an account's latest posts, with the products they seem to sell, kept
     * until the owner has added the ones they want (or starts another read).
     */
    public function up(): void
    {
        Schema::create('post_product_scans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('channel_connection_id')->constrained()->cascadeOnDelete();
            $table->string('status', 16)->default('reading');
            $table->unsignedInteger('posts_read')->default(0);
            $table->json('items')->nullable();
            $table->boolean('by_ai')->default(false);
            $table->text('error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('post_product_scans');
    }
};
