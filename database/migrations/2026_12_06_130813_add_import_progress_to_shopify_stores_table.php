<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How far the running import is, for the progress bar on Connected accounts.
     */
    public function up(): void
    {
        Schema::table('shopify_stores', function (Blueprint $table) {
            $table->unsignedInteger('import_total')->nullable()->after('import_summary');
            $table->unsignedInteger('import_done')->default(0)->after('import_total');
        });
    }

    public function down(): void
    {
        Schema::table('shopify_stores', function (Blueprint $table) {
            $table->dropColumn(['import_total', 'import_done']);
        });
    }
};
