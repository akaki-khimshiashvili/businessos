<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Web traffic per minute: how many requests, how fast, and how many failed. Feeds the admin health page.
     */
    public function up(): void
    {
        Schema::create('request_metrics', function (Blueprint $table) {
            $table->id();
            $table->timestamp('bucket')->unique();
            $table->unsignedInteger('requests')->default(0);
            $table->unsignedInteger('server_errors')->default(0);
            $table->unsignedInteger('client_errors')->default(0);
            $table->unsignedInteger('slow')->default(0);
            $table->unsignedBigInteger('total_ms')->default(0);
            $table->unsignedInteger('max_ms')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_metrics');
    }
};
