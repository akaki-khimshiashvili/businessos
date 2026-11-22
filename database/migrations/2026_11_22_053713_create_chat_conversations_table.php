<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('chat_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('channel', 16);
            $table->string('status', 16)->default('open');
            $table->string('intent', 16);
            $table->json('tags');
            $table->unsignedTinyInteger('confidence');
            $table->string('analyzer', 32);
            $table->string('buyer_name', 120)->nullable();
            $table->string('language', 5)->default('ka');
            $table->text('transcript');
            $table->json('messages');
            $table->json('extracted');
            $table->timestamps();

            $table->index(['shop_id', 'status', 'intent']);
            $table->index(['shop_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('chat_conversations');
    }
};
