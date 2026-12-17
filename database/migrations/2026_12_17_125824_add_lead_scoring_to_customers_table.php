<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('lead_level')->nullable();
            $table->string('lead_reason', 200)->nullable();
            // Someone from the team set the level: automatic signals leave it alone.
            $table->boolean('lead_by_person')->default(false);
            $table->timestamp('lead_updated_at')->nullable();
            // When a lead became a customer (client); null for people who were customers from the start.
            $table->timestamp('converted_at')->nullable();
            $table->index(['shop_id', 'lead_level']);
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'lead_level']);
            $table->dropColumn(['lead_level', 'lead_reason', 'lead_by_person', 'lead_updated_at', 'converted_at']);
        });
    }
};
