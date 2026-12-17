<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The card a shop is billed from gets its own table (it can be added before any plan is bought, changed or
     * removed), subscriptions learn when they started and when a paid-ahead plan takes over, and payments learn
     * about refunds.
     */
    public function up(): void
    {
        Schema::create('saved_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            /* Flitt's token for the card (encrypted). */
            $table->text('token');
            $table->string('mask', 32)->nullable();
            $table->string('type', 20)->nullable();
            $table->timestamps();
        });

        // Tokens are copied as they are: both columns use the same encrypted cast.
        DB::table('subscriptions')->whereNotNull('card_token')->orderBy('id')->each(function (object $subscription): void {
            DB::table('saved_cards')->insert([
                'shop_id' => $subscription->shop_id,
                'token' => $subscription->card_token,
                'mask' => $subscription->card_mask,
                'type' => $subscription->card_type,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn(['card_token', 'card_mask', 'card_type']);
            $table->timestamp('started_at')->nullable();
            /* A different plan already paid for by an early renewal: when it takes over. */
            $table->timestamp('switch_at')->nullable()->index();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('refund_requested_at')->nullable()->index();
            $table->timestamp('refunded_at')->nullable();
            /* What the shop had before this payment was applied: a refund puts it back. */
            $table->json('before')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['refund_requested_at', 'refunded_at', 'before']);
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn(['started_at', 'switch_at']);
            $table->text('card_token')->nullable();
            $table->string('card_mask', 32)->nullable();
            $table->string('card_type', 20)->nullable();
        });

        DB::table('saved_cards')->orderBy('id')->each(function (object $card): void {
            DB::table('subscriptions')->where('shop_id', $card->shop_id)->update([
                'card_token' => $card->token,
                'card_mask' => $card->mask,
                'card_type' => $card->type,
            ]);
        });

        Schema::dropIfExists('saved_cards');
    }
};
