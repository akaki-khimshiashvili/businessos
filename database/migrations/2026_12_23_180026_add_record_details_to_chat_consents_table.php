<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Everything that shows who answered, what they were shown and when, kept on the record itself: it has to stand on
     * its own after the chat's words are erased and the chat is deleted.
     */
    public function up(): void
    {
        Schema::table('chat_consents', function (Blueprint $table) {
            $table->text('reply')->change();
            $table->string('channel', 20)->nullable();
            $table->string('account_id', 64)->nullable();
            $table->string('contact_name', 160)->nullable();
            $table->string('contact_account', 160)->nullable();
            $table->string('contact_phone', 32)->nullable();
            $table->string('clinic_name', 160)->nullable();
            $table->string('clinic_account', 160)->nullable();
            $table->timestamp('asked_at')->nullable();
            $table->timestamp('replied_at')->nullable();
            // Meta's message ids have no fixed length.
            $table->text('question_mid')->nullable();
            $table->text('reply_mid')->nullable();
            $table->text('page_html')->nullable();

            $table->index(['shop_id', 'channel', 'account_id']);
        });
    }

    public function down(): void
    {
        Schema::table('chat_consents', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'channel', 'account_id']);
            $table->dropColumn(['channel', 'account_id', 'contact_name', 'contact_account', 'contact_phone', 'clinic_name', 'clinic_account', 'asked_at', 'replied_at', 'question_mid', 'reply_mid', 'page_html']);
        });
    }
};
