<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What shops write to BusinessOS: a request for help, an idea for a new feature, something that does not work, a
     * question about their plan. Answered from the admin console; the answer shows in the shop's app.
     */
    public function up(): void
    {
        Schema::create('support_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category', 20)->index();
            $table->string('subject', 160);
            $table->text('message');
            $table->string('status', 20)->index();
            /* Where they were in the app when they wrote (helps reproduce problems). */
            $table->string('page_url', 2048)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->text('reply')->nullable();
            $table->timestamp('replied_at')->nullable();
            $table->string('replied_by')->nullable();
            /* The operators' own notes, never shown to the shop. */
            $table->text('internal_note')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_requests');
    }
};
