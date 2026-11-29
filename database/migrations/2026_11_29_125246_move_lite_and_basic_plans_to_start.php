<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The Lite and Basic plans were removed: shops, subscriptions and payments that named them move to Start ("Starter").
     */
    public function up(): void
    {
        $removed = ['lite', 'basic'];

        DB::table('subscriptions')->whereIn('plan', $removed)->update(['plan' => 'start']);
        DB::table('subscriptions')->whereIn('pending_plan', $removed)->update(['pending_plan' => 'start']);
        DB::table('payments')->whereIn('plan', $removed)->update(['plan' => 'start']);

        DB::table('shops')
            ->whereRaw("settings->>'plan' in ('lite', 'basic')")
            ->update(['settings' => DB::raw("jsonb_set(settings::jsonb, '{plan}', '\"start\"')")]);
    }

    /**
     * The old plan of each row is not kept, so there is nothing to put back.
     */
    public function down(): void
    {
        //
    }
};
