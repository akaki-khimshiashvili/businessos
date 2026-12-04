<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each staff member may do (see App\Enums\StaffPermission): the owner's switches, per person. Null means the
 * defaults, which are what staff could always do. Invites carry the access chosen when inviting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_members', function (Blueprint $table) {
            $table->json('permissions')->nullable()->after('role');
        });

        Schema::table('invites', function (Blueprint $table) {
            $table->json('permissions')->nullable()->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('shop_members', function (Blueprint $table) {
            $table->dropColumn('permissions');
        });

        Schema::table('invites', function (Blueprint $table) {
            $table->dropColumn('permissions');
        });
    }
};
