<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The plan's product limit: which products are hidden only because of it (Shopify is not told about those), and how
     * many a spreadsheet import saved hidden for that reason.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('hidden_by_limit')->default(false);
        });

        Schema::table('product_imports', function (Blueprint $table) {
            $table->unsignedInteger('hidden_count')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('hidden_by_limit');
        });

        Schema::table('product_imports', function (Blueprint $table) {
            $table->dropColumn('hidden_count');
        });
    }
};
