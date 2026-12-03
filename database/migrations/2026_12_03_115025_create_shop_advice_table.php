<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The latest "what to do next" advice for a shop, worked out from its ads, sales, stock and buyers.
     */
    public function up(): void
    {
        Schema::create('shop_advice', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('items');
            // ai: written by Claude; rules: the built-in checks (no AI service, or it failed).
            $table->string('source', 8);
            $table->string('locale', 5);
            $table->timestamp('generated_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_advice');
    }
};
