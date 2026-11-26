<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Problems the operators were alerted about (by email / Telegram), one row per problem: the same problem happening
     * again counts up instead of alerting again, until it is resolved.
     */
    public function up(): void
    {
        Schema::create('ops_alerts', function (Blueprint $table) {
            $table->id();
            /* What the problem is, e.g. "health.queue", "error.<fingerprint>", "billing.lapsed.12". */
            $table->string('key', 120);
            $table->string('level', 10);
            $table->string('title');
            $table->text('body')->nullable();
            $table->jsonb('context')->nullable();
            $table->unsignedBigInteger('shop_id')->nullable()->index();
            $table->unsignedInteger('occurrences')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolved_by')->nullable();

            $table->index(['key', 'resolved_at']);
            $table->index('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ops_alerts');
    }
};
