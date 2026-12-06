<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Shopify store a shop imports its products from: one per shop, reached with the token from the owner's approval.
     */
    public function up(): void
    {
        Schema::create('shopify_stores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('domain')->unique();
            $table->string('name');
            $table->string('currency', 3)->nullable();
            $table->text('access_token');
            $table->string('scopes');
            $table->string('status')->default('active');
            $table->text('last_error')->nullable();
            $table->timestamp('imported_at')->nullable();
            $table->json('import_summary')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopify_stores');
    }
};
