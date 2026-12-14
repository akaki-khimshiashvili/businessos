<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The Lite plan was removed: shops, subscriptions and payments that named it move to Start ("Starter").
     */
    public function up(): void
    {
        DB::table('subscriptions')->where('plan', 'lite')->update(['plan' => 'start']);
        DB::table('subscriptions')->where('pending_plan', 'lite')->update(['pending_plan' => 'start']);
        DB::table('payments')->where('plan', 'lite')->update(['plan' => 'start']);

        DB::table('shops')
            ->whereRaw("settings->>'plan' = 'lite'")
            ->update(['settings' => DB::raw("jsonb_set(settings::jsonb, '{plan}', '\"start\"')")]);
    }

    /**
     * Which rows were Lite is not kept, so there is nothing to put back.
     */
    public function down(): void
    {
        //
    }
};
