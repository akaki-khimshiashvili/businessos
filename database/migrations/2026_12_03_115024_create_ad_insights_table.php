<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One ad's results on one day, as Meta reports them. Money in the ad account currency's minor units.
     */
    public function up(): void
    {
        Schema::create('ad_insights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ad_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedInteger('spend')->default(0);
            $table->unsignedInteger('impressions')->default(0);
            $table->unsignedInteger('reach')->default(0);
            $table->unsignedInteger('clicks')->default(0);
            // Likes, comments, shares, saves and other taps on the ad's post.
            $table->unsignedInteger('engagements')->default(0);
            // Conversations started in Messenger / Instagram Direct from the ad.
            $table->unsignedInteger('messages')->default(0);
            // Purchases Meta counts (website pixel), and their value.
            $table->unsignedInteger('purchases')->default(0);
            $table->unsignedInteger('purchase_value')->default(0);
            $table->timestamps();

            $table->unique(['ad_id', 'date']);
            $table->index(['shop_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_insights');
    }
};
