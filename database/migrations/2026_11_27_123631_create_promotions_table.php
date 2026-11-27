<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sales the shop runs ("−20% on dresses", "1+1", "3 for 100 ₾", free delivery from 150 ₾). Prices everywhere (the AI
     * assistant, order totals, orders made from chats) follow the sales that are running. See App\Enums\PromotionType.
     */
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('type', 24);
            /* The kind's numbers (percent, amounts in tetri, buy/get counts, gift product). */
            $table->jsonb('settings');
            /* Every product, or only the ones in product_promotion. */
            $table->boolean('all_products')->default(false);
            /* First and last day, in the shop's time zone; open-ended when empty. */
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->boolean('is_active')->default(true);
            /* Conditions the AI tells buyers ("only for online orders"). */
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'is_active']);
        });

        Schema::create('product_promotion', function (Blueprint $table) {
            $table->foreignId('promotion_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();

            $table->primary(['promotion_id', 'product_id']);
            $table->index('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_promotion');
        Schema::dropIfExists('promotions');
    }
};
