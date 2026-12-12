<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A request becomes a conversation: the shop and BusinessOS write back and forth until one of them closes it. The
     * single answer a request used to hold becomes its first message.
     */
    public function up(): void
    {
        Schema::create('support_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_request_id')->constrained()->cascadeOnDelete();
            /* Who in the shop wrote it; empty for BusinessOS. */
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('from_admin')->default(false);
            $table->string('admin_email')->nullable();
            $table->text('body');
            $table->timestamps();
        });

        Schema::table('support_requests', function (Blueprint $table) {
            /* The shop wrote last: the console has something to answer. */
            $table->boolean('awaiting_reply')->default(true);
        });

        DB::table('support_requests')->whereNotNull('reply')->orderBy('id')->each(function (object $request): void {
            DB::table('support_messages')->insert([
                'support_request_id' => $request->id,
                'from_admin' => true,
                'admin_email' => $request->replied_by,
                'body' => $request->reply,
                'created_at' => $request->replied_at ?? $request->updated_at,
                'updated_at' => $request->replied_at ?? $request->updated_at,
            ]);
        });

        DB::table('support_requests')->whereNotNull('reply')->orWhereIn('status', ['done', 'declined'])->update(['awaiting_reply' => false]);

        Schema::table('support_requests', function (Blueprint $table) {
            $table->dropColumn('reply');
        });
    }

    public function down(): void
    {
        Schema::table('support_requests', function (Blueprint $table) {
            $table->text('reply')->nullable();
            $table->dropColumn('awaiting_reply');
        });

        DB::table('support_messages')->where('from_admin', true)->orderBy('id')->each(function (object $message): void {
            DB::table('support_requests')->where('id', $message->support_request_id)->update(['reply' => $message->body]);
        });

        Schema::dropIfExists('support_messages');
    }
};
