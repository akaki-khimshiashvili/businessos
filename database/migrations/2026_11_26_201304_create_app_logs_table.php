<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The app's log lines (info and up), searchable in the admin panel. The log files stay as they are; this is a copy
     * with the request id, user and shop attached, kept for config('businessos.health.log_days') days.
     */
    public function up(): void
    {
        Schema::create('app_logs', function (Blueprint $table) {
            $table->id();
            /* Monolog's level number (100 debug … 600 emergency), for "this level and worse" filters. */
            $table->unsignedSmallInteger('level')->index();
            $table->string('level_name', 16);
            $table->string('channel', 32);
            $table->text('message');
            $table->jsonb('context')->nullable();
            /* Ties every line of one request (or the jobs it queued) together. */
            $table->string('request_id', 36)->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('shop_id')->nullable();
            $table->string('method', 10)->nullable();
            $table->string('url', 2048)->nullable();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_logs');
    }
};
