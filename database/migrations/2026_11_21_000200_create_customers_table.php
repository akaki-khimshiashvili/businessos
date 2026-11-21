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
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('phone', 16)->nullable();
            $table->string('instagram_handle', 64)->nullable();
            $table->string('facebook_id', 64)->nullable();
            $table->string('city', 80)->nullable();
            $table->string('address')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('refused_count')->default(0);
            $table->unsignedBigInteger('total_spent')->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'phone']);
            $table->index(['shop_id', 'name']);
            $table->index(['shop_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
