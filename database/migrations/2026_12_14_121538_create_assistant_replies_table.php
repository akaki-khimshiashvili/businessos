<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One former AI chat is worth this many AI replies. */
    private const REPLIES_PER_CHAT = 20;

    /**
     * The AI quota counts replies instead of chat sessions: one row per reply, and what was bought or set as a number
     * of chats (payments, custom plans, extra chats, running trials) becomes 20 replies per chat.
     */
    public function up(): void
    {
        Schema::create('assistant_replies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('chat_conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('from_credit')->default(false);
            $table->timestamp('created_at');

            $table->index(['shop_id', 'from_credit', 'created_at']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->renameColumn('ai_chats', 'ai_replies');
        });
        DB::table('payments')->whereNotNull('ai_replies')->update(['ai_replies' => DB::raw('ai_replies * '.self::REPLIES_PER_CHAT)]);

        $this->convertSettings(
            ['ai_chats_per_month' => 'ai_replies_per_month', 'ai_chat_credits' => 'ai_reply_credits'],
            ['ai_chats' => 'ai_replies'],
            fn (int $chats): int => $chats * self::REPLIES_PER_CHAT,
        );

        Schema::dropIfExists('assistant_chats');
    }

    /**
     * The old tables and names come back; which chat sessions were counted before cannot be restored.
     */
    public function down(): void
    {
        Schema::create('assistant_chats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('chat_conversation_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('session_from');
            $table->boolean('from_credit')->default(false);
            $table->timestamp('counted_at')->nullable();
            $table->timestamp('created_at');

            $table->unique(['chat_conversation_id', 'session_from']);
            $table->index(['shop_id', 'created_at']);
            $table->index(['shop_id', 'counted_at']);
        });

        DB::table('payments')->whereNotNull('ai_replies')->update(['ai_replies' => DB::raw('ai_replies / '.self::REPLIES_PER_CHAT)]);
        Schema::table('payments', function (Blueprint $table) {
            $table->renameColumn('ai_replies', 'ai_chats');
        });

        $this->convertSettings(
            ['ai_replies_per_month' => 'ai_chats_per_month', 'ai_reply_credits' => 'ai_chat_credits'],
            ['ai_replies' => 'ai_chats'],
            fn (int $replies): int => intdiv($replies, self::REPLIES_PER_CHAT),
        );

        Schema::dropIfExists('assistant_replies');
    }

    /**
     * Renames and converts the numbers kept in shops.settings.
     *
     * @param  array<string, string>  $keys  Old => new, at the top level
     * @param  array<string, string>  $trialKeys  Old => new, inside "trial"
     * @param  callable(int): int  $convert
     */
    private function convertSettings(array $keys, array $trialKeys, callable $convert): void
    {
        $rename = function (array &$values, array $names) use ($convert): void {
            foreach ($names as $old => $new) {
                if (array_key_exists($old, $values)) {
                    $values[$new] = $values[$old] === null ? null : $convert((int) $values[$old]);
                    unset($values[$old]);
                }
            }
        };

        DB::table('shops')->whereNotNull('settings')->select(['id', 'settings'])->chunkById(200, function ($shops) use ($keys, $trialKeys, $rename): void {
            foreach ($shops as $shop) {
                $settings = json_decode((string) $shop->settings, true);

                if (! is_array($settings)) {
                    continue;
                }

                $converted = $settings;
                $rename($converted, $keys);

                if (is_array($converted['trial'] ?? null)) {
                    $rename($converted['trial'], $trialKeys);
                }

                if ($converted !== $settings) {
                    DB::table('shops')->where('id', $shop->id)->update(['settings' => json_encode($converted)]);
                }
            }
        });
    }
};
