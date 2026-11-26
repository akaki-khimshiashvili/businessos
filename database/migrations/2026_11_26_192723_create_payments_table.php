<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every payment a shop made (or tried to make) through Flitt: first payments, renewals and AI chat top-ups.
     * Kept when the shop is deleted (shop_id becomes null): they are accounting records.
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('order_id', 64)->unique();
            $table->string('kind', 20);
            $table->string('plan', 20)->nullable();
            $table->string('period', 10)->nullable();
            $table->unsignedInteger('ai_chats')->nullable();
            $table->unsignedInteger('amount');
            $table->string('currency', 3)->default('GEL');
            $table->string('status', 20)->index();
            $table->string('flitt_payment_id', 32)->nullable();
            $table->string('card_mask', 32)->nullable();
            $table->string('response_code', 16)->nullable();
            $table->string('failure_reason')->nullable();
            $table->timestamp('paid_at')->nullable()->index();
            $table->timestamps();

            $table->index(['shop_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
