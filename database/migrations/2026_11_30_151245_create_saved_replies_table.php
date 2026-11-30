<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The team's own ready answers ("we are closed on Sunday", delivery times), put into the reply box with one tap.
     */
    public function up(): void
    {
        Schema::create('saved_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('title', 60);
            $table->text('body');
            $table->timestamps();

            $table->index(['shop_id', 'title']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_replies');
    }
};
