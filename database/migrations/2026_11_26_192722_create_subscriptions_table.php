<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A shop's paid plan: what it pays for, until when, and the saved card (Flitt rectoken) that renews it.
     */
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('plan', 20);
            $table->string('period', 10);
            $table->string('status', 20)->index();
            $table->timestamp('current_period_ends_at')->index();
            /* A cheaper plan chosen mid-period: it starts at the next renewal. */
            $table->string('pending_plan', 20)->nullable();
            $table->string('pending_period', 10)->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            /* Flitt's token for the saved card (encrypted). */
            $table->text('card_token')->nullable();
            $table->string('card_mask', 32)->nullable();
            $table->string('card_type', 20)->nullable();
            $table->unsignedSmallInteger('failed_attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};
