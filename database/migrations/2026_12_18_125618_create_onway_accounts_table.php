<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Onway.ge courier account of a shop (one per shop): the API login and where Onway collects the parcels.
     */
    public function up(): void
    {
        Schema::create('onway_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('username');
            $table->text('api_key');
            $table->string('pickup_name');
            $table->string('pickup_phone', 32);
            $table->string('pickup_city');
            $table->string('pickup_address');
            $table->string('pickup_company')->nullable();
            $table->decimal('default_weight', 8, 2)->default(1);
            $table->string('status')->default('active');
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onway_accounts');
    }
};
