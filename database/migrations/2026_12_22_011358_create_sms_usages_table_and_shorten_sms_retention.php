<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Counters only (no numbers, no texts): they outlive the messages, which are deleted after 30 days.
        Schema::create('sms_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            // The calendar month on the shop's clock, "2026-12".
            $table->string('month', 7);
            $table->unsignedInteger('segments')->default(0);
            $table->unsignedInteger('messages')->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'month']);
        });

        // The text is only needed until the message is sent; it is not kept after that.
        Schema::table('sms_messages', function (Blueprint $table) {
            $table->text('text')->nullable()->change();
        });

        // Start the counters from what is there (created_at is kept on the app's Tbilisi clock).
        DB::statement("insert into sms_usages (shop_id, month, segments, messages, created_at, updated_at)
            select shop_id, to_char(created_at, 'YYYY-MM'), sum(segments), count(*), now(), now()
            from sms_messages where status in ('queued', 'sending', 'sent') group by 1, 2");

        DB::table('sms_messages')->whereIn('status', ['sent', 'failed', 'skipped_cap', 'skipped_disabled', 'skipped_number', 'skipped_stale'])->update(['text' => null]);
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_usages');
    }
};
