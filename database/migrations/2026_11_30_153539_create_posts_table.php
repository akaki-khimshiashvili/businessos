<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Posts the shop publishes on its Instagram account and Facebook Page from here: photos and a caption, now or at a
     * set time. Each account it goes to has its own result (published with a link, or why Meta refused).
     */
    public function up(): void
    {
        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('caption');
            // [{path, width, height}]: JPEG photos in the order they appear (a carousel when more than one).
            $table->json('media');
            $table->string('status', 20);
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'created_at']);
            $table->index(['status', 'scheduled_at']);
        });

        Schema::create('post_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('post_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_connection_id')->nullable()->constrained()->nullOnDelete();
            // Kept when the account is disconnected later, so the list still says where it went.
            $table->string('provider', 20);
            $table->string('account_name');
            $table->string('status', 20);
            $table->string('external_id')->nullable();
            $table->string('permalink', 500)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('post_targets');
        Schema::dropIfExists('posts');
    }
};
