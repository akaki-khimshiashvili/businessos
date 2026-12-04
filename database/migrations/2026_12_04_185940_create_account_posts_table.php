<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What is on the shop's Instagram accounts and Facebook Pages (made here or in Meta's own apps), with the product each
     * post shows: buyers answer a post, share it or paste its link and ask the price, and the assistant then knows which
     * product they mean. The product is worked out automatically, and the owner can set it.
     */
    public function up(): void
    {
        Schema::create('account_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_connection_id')->constrained()->cascadeOnDelete();
            // Meta's id: the Instagram media id or the Facebook post id (what replies, shares and comments point to).
            $table->string('external_id', 100);
            // The short code in an Instagram link (instagram.com/p/<code>/), for links buyers paste.
            $table->string('shortcode', 64)->nullable();
            $table->string('permalink', 500)->nullable();
            $table->text('caption')->nullable();
            // Fingerprint of the post's picture, so a screenshot of the post is recognised too.
            $table->string('image_hash', 16)->nullable();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            // How the product was found: app (posted from here), caption, photo, or owner (set by hand; never overwritten).
            $table->string('product_source', 10)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['channel_connection_id', 'external_id']);
            $table->index(['shop_id', 'shortcode']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_posts');
    }
};
