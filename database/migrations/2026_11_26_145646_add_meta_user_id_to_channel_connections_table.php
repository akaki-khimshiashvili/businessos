<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Facebook / Instagram user who connected the account (Meta's app-scoped id). Meta's deauthorize and data
     * deletion callbacks name this user, so the app can find their connections.
     */
    public function up(): void
    {
        Schema::table('channel_connections', function (Blueprint $table) {
            $table->string('meta_user_id', 64)->nullable()->after('connected_by')->index();
        });
    }

    public function down(): void
    {
        Schema::table('channel_connections', function (Blueprint $table) {
            $table->dropColumn('meta_user_id');
        });
    }
};
