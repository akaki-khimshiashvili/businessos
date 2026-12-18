<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The parcel weight is never guessed: it comes from the products' weights or from the owner, so no usual weight is kept.
     */
    public function up(): void
    {
        Schema::table('onway_accounts', function (Blueprint $table) {
            $table->dropColumn('default_weight');
        });
    }

    public function down(): void
    {
        Schema::table('onway_accounts', function (Blueprint $table) {
            $table->decimal('default_weight', 8, 2)->default(1);
        });
    }
};
