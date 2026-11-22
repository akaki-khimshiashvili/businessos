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
        Schema::table('customers', function (Blueprint $table) {
            // "lead" = wrote to the shop but has not bought yet; "customer" = has bought. Existing rows are customers.
            $table->string('stage', 16)->default('customer')->after('name');
            $table->string('source_channel', 16)->nullable()->after('stage');
            $table->timestamp('last_contacted_at')->nullable()->after('total_spent');

            $table->index(['shop_id', 'stage', 'last_contacted_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'stage', 'last_contacted_at']);
            $table->dropColumn(['stage', 'source_channel', 'last_contacted_at']);
        });
    }
};
