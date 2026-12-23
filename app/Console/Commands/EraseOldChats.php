<?php

namespace App\Console\Commands;

use App\Models\ChatConversation;
use App\Models\Scopes\ShopScope;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

#[Signature('chats:erase-old')]
#[Description('Delete the messages, photos and contact details of chats with no new message for the retention period')]
class EraseOldChats extends Command
{
    public function handle(): int
    {
        $erased = 0;

        $this->quiet()->select('id')->eachById(function (ChatConversation $found) use (&$erased): void {
            DB::transaction(function () use ($found, &$erased): void {
                // Read again under a lock: the buyer may have written a moment ago, and that message must not be lost.
                $conversation = $this->quiet()->lockForUpdate()->find($found->id);

                if ($conversation !== null) {
                    $conversation->eraseWords();
                    $erased++;
                }
            });
        }, 100);

        $this->components->info("Erased {$erased} chat(s).");

        return self::SUCCESS;
    }

    /**
     * @return Builder<ChatConversation>
     */
    private function quiet(): Builder
    {
        return ChatConversation::withoutGlobalScope(ShopScope::class)
            ->withWords()
            ->where('last_message_at', '<', now()->subDays((int) config('businessos.legal.retention.chat_days')));
    }
}
