<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A shop's connected Facebook Page or Instagram professional account, whose messages are imported automatically.
     */
    public function up(): void
    {
        Schema::create('channel_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('provider', 16);
            /* Page id (Facebook) or Instagram user id: the "entry.id" Meta's webhooks are addressed to. */
            $table->string('external_id', 64);
            $table->string('name', 160);
            $table->string('username', 120)->nullable();
            /* Encrypted by the model; null for demo connections. */
            $table->text('access_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->string('status', 16)->default('active');
            $table->string('last_error', 255)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->timestamps();

            /* One account belongs to one shop: a second shop connecting it takes it over. */
            $table->unique(['provider', 'external_id']);
            $table->index(['shop_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_connections');
    }
};
