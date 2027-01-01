<?php

namespace App\Services\Chat;

use App\Enums\ChatStatus;
use App\Enums\HandoffReason;
use App\Enums\StaffPermission;
use App\Events\ChatUpdated;
use App\Models\ChatConversation;
use App\Models\Shop;
use App\Models\ShopMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Who from the team is answering a chat. The first person to take it has it: everyone else sees their name and cannot
 * write until they take it over on purpose. One person may have any number of chats.
 *
 * A claim ends when the chat is finished, given back to the assistant or released, and lapses by itself when its person
 * has not written for a while (ChatConversation::isClaimed).
 */
class ChatClaims
{
    /**
     * Gives the chat to this person, unless a colleague has it. Decided under a lock on the chat, so of several people
     * pressing at the same moment exactly one gets it.
     *
     * @param  bool  $instead  Take it even from a colleague
     * @param  bool  $fromAssistant  Also stop the assistant, when it is the one answering
     * @return bool Whether this person has the chat now; $conversation is up to date either way
     */
    public function take(ChatConversation $conversation, User $user, bool $instead = false, bool $fromAssistant = false): bool
    {
        [$taken, $changed] = DB::transaction(function () use ($conversation, $user, $instead, $fromAssistant): array {
            $chat = ChatConversation::query()->lockForUpdate()->findOrFail($conversation->id);

            if ($chat->status !== ChatStatus::Open) {
                // A finished chat is nobody's; writing in it once more is fine.
                $conversation->setRawAttributes($chat->getAttributes(), true);

                return [true, false];
            }

            if (! $instead && $chat->isClaimedByOther($user->id)) {
                $conversation->setRawAttributes($chat->getAttributes(), true);

                return [false, false];
            }

            $changed = ! $chat->isClaimed() || $chat->claimed_by !== $user->id;
            $chat->claimFor($user);

            if ($fromAssistant && ($chat->isAnsweredByAi() || $chat->handoff_reason === HandoffReason::Comment)) {
                $chat->handOff(HandoffReason::TakenOver);
                $changed = true;
            }

            $chat->save();
            $conversation->setRawAttributes($chat->getAttributes(), true);

            return [true, $changed];
        });

        $conversation->unsetRelation('claimer');

        if ($changed) {
            ChatUpdated::dispatch($conversation->shop_id, $conversation->id);
        }

        return $taken;
    }

    /**
     * The person lets go of the chat: any colleague can take it. Somebody else's claim is left alone.
     */
    public function release(ChatConversation $conversation, User $user): void
    {
        $released = ChatConversation::query()->whereKey($conversation->id)->where('claimed_by', $user->id)
            ->update(['claimed_by' => null, 'claimed_at' => null]);

        if ($released > 0) {
            ChatUpdated::dispatch($conversation->shop_id, $conversation->id);
        }
    }

    /**
     * Someone left the team, or may no longer answer chats: theirs are free again.
     */
    public function releaseAll(Shop $shop, int $userId): void
    {
        $ids = ChatConversation::query()->where('claimed_by', $userId)->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        ChatConversation::query()->whereKey($ids)->where('claimed_by', $userId)->update(['claimed_by' => null, 'claimed_at' => null]);
        // One is enough: every list and open chat of the shop refreshes.
        ChatUpdated::dispatch($shop->id, (int) $ids->first());
    }

    /**
     * Whether more than one person answers this shop's chats: alone, there is nobody to keep out.
     */
    public function hasTeam(Shop $shop): bool
    {
        return $shop->members()->get()->filter(fn (ShopMember $member): bool => $member->allows(StaffPermission::Chats))->count() > 1;
    }
}
