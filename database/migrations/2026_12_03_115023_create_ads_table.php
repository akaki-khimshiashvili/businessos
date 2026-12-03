<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each ad of the shop's ad account, with its campaign, picture and text, and the product it shows (when recognised).
     */
    public function up(): void
    {
        Schema::create('ads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ad_account_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 64);
            $table->string('name', 255);
            $table->string('campaign_external_id', 64)->nullable();
            $table->string('campaign_name', 255)->nullable();
            $table->string('adset_name', 255)->nullable();
            // ACTIVE, PAUSED, ARCHIVED… as Meta reports it (effective status).
            $table->string('status', 32)->nullable();
            $table->text('thumbnail_url')->nullable();
            $table->text('body')->nullable();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamps();

            $table->unique(['ad_account_id', 'external_id']);
            $table->index(['shop_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ads');
    }
};
