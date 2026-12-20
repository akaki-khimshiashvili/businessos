<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_members', function (Blueprint $table) {
            $table->string('greeted_on', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shop_members', function (Blueprint $table) {
            $table->dropColumn('greeted_on');
        });
    }
};
