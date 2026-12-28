<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What each buyer of an online shop showed while deciding, one row per time they came to buy. Signals only, never
     * their words: the row outlives the chat, so what led to an order can be learned from.
     */
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('chat_conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_current')->default(true);
            $table->jsonb('signals');
            $table->string('level', 10);
            $table->string('stage', 10);
            $table->unsignedSmallInteger('score')->default(0);
            $table->unsignedSmallInteger('message_score')->default(0);
            $table->unsignedSmallInteger('peak_score')->default(0);
            $table->string('trend', 4)->nullable();
            $table->boolean('dropped')->default(false);
            $table->unsignedInteger('buyer_messages')->default(0);
            $table->unsignedInteger('longest_wait')->default(0);
            $table->timestamp('started_at');
            $table->timestamp('last_buyer_at');
            $table->timestamp('waiting_since')->nullable();
            $table->timestamp('hot_told_at')->nullable();
            $table->timestamp('ordered_at')->nullable();
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'is_current', 'score']);
            $table->index(['customer_id', 'started_at']);
        });

        DB::statement('create unique index leads_one_current_per_customer on leads (customer_id) where is_current');
    }

    public function down(): void
    {
        Schema::dropIfExists('leads');
    }
};
