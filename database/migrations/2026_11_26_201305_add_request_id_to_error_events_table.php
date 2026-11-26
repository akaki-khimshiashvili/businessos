<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The request the error last happened in, to open its log lines from the error page.
     */
    public function up(): void
    {
        Schema::table('error_events', function (Blueprint $table) {
            $table->string('request_id', 36)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('error_events', function (Blueprint $table) {
            $table->dropColumn('request_id');
        });
    }
};
