<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The shop's Meta ad account (one per shop): its ads and their results are read from Meta's Marketing API.
     */
    public function up(): void
    {
        Schema::create('ad_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            // "act_123…" as Meta names it.
            $table->string('external_id', 64);
            $table->string('name', 160);
            // What Meta bills the account in (spend is stored in its minor units).
            $table->string('currency', 3)->default('GEL');
            $table->text('access_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->string('status', 16)->default('active');
            $table->string('last_error', 255)->nullable();
            $table->timestamp('synced_at')->nullable();
            // Made-up ads to try the page with: never calls Meta.
            $table->boolean('is_demo')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_accounts');
    }
};
