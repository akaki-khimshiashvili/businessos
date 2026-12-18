<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Onway's id of the city where it collects parcels (from_city_id); pickup_city keeps the name.
     */
    public function up(): void
    {
        Schema::table('onway_accounts', function (Blueprint $table) {
            $table->unsignedInteger('pickup_city_id')->nullable()->after('pickup_city');
        });
    }

    public function down(): void
    {
        Schema::table('onway_accounts', function (Blueprint $table) {
            $table->dropColumn('pickup_city_id');
        });
    }
};
