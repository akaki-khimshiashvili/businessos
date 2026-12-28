<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which comments under the shop's posts were followed by a direct message to their writer: shown next to each comment
     * on the Posts page. One row per comment that reached us.
     */
    public function up(): void
    {
        Schema::create('comment_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('channel_connection_id')->constrained()->cascadeOnDelete();
            $table->foreignId('chat_conversation_id')->nullable()->index()->constrained()->nullOnDelete();
            // Meta's comment id.
            $table->string('comment_id', 100);
            // When a direct message was sent to the person; null: not yet.
            $table->timestamp('messaged_at')->nullable();
            $table->boolean('by_assistant')->default(false);
            $table->timestamps();

            $table->unique(['channel_connection_id', 'comment_id']);
        });

        $this->addEarlierComments();
    }

    public function down(): void
    {
        Schema::dropIfExists('comment_messages');
    }

    /**
     * Comments already in the chats: messaged when the shop wrote in the same chat afterwards.
     */
    private function addEarlierComments(): void
    {
        DB::table('chat_conversations')->whereNotNull('channel_connection_id')->whereRaw("cast(messages as text) like '%comment\_%'")
            ->select(['id', 'shop_id', 'channel_connection_id', 'messages'])
            ->chunkById(200, function ($chats): void {
                foreach ($chats as $chat) {
                    $open = [];
                    $rows = [];

                    foreach ((array) json_decode($chat->messages, true) as $message) {
                        if ($message['fromShop'] ?? false) {
                            foreach ($open as $id) {
                                $rows[$id]['messaged_at'] = isset($message['at']) ? Carbon::parse($message['at'])->setTimezone(config('app.timezone')) : now();
                                $rows[$id]['by_assistant'] = (bool) ($message['byAssistant'] ?? false);
                            }

                            $open = [];
                        } elseif (($message['comment'] ?? false) === true && str_starts_with((string) ($message['mid'] ?? ''), 'comment_')) {
                            $id = substr($message['mid'], strlen('comment_'));
                            $open[] = $id;
                            $rows[$id] = [
                                'shop_id' => $chat->shop_id, 'channel_connection_id' => $chat->channel_connection_id, 'chat_conversation_id' => $chat->id,
                                'comment_id' => $id, 'messaged_at' => null, 'by_assistant' => false, 'created_at' => now(), 'updated_at' => now(),
                            ];
                        }
                    }

                    DB::table('comment_messages')->insertOrIgnore(array_values($rows));
                }
            });
    }
};
