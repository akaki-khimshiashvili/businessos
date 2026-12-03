<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A WhatsApp number belongs to a WhatsApp Business Account (its webhooks and templates live there), and is registered
     * for the Cloud API with a 6-digit PIN that registering it again needs.
     */
    public function up(): void
    {
        Schema::table('channel_connections', function (Blueprint $table) {
            $table->string('business_account_id', 64)->nullable()->after('external_id');
            $table->text('registration_pin')->nullable()->after('access_token');
        });
    }

    public function down(): void
    {
        Schema::table('channel_connections', function (Blueprint $table) {
            $table->dropColumn(['business_account_id', 'registration_pin']);
        });
    }
};
