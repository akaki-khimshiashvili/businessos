<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('appointment_id')->nullable()->constrained()->nullOnDelete();
            // confirmed | moved | cancelled | test
            $table->string('kind', 20);
            // The client's number, encrypted (see the model); null when it was not a mobile and nothing was sent.
            $table->text('phone')->nullable();
            $table->text('text');
            $table->unsignedSmallInteger('length');
            $table->unsignedSmallInteger('segments');
            // queued | sending | sent | failed | skipped_cap | skipped_disabled | skipped_number | skipped_stale
            $table->string('status', 20)->default('queued');
            $table->string('provider_id', 80)->nullable();
            $table->string('error', 250)->nullable();
            $table->timestamp('sent_at')->nullable();
            // What the provider's report said, as it said it.
            $table->string('delivered_status', 60)->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'created_at']);
            $table->index(['shop_id', 'appointment_id']);
            $table->index(['status', 'sent_at']);
        });

        // A visit gets one confirmation, however many times the code runs.
        DB::statement("create unique index sms_messages_once_per_visit on sms_messages (appointment_id, kind) where kind = 'confirmed' and appointment_id is not null");
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_messages');
    }
};
