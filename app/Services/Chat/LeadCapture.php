<?php

namespace App\Services\Chat;

use App\Enums\CustomerStage;
use App\Enums\OrderChannel;
use App\Models\ChatConversation;
use App\Models\Customer;

/**
 * Keeps everyone who writes to the shop, so a buyer who only asked "do you deliver to Batumi?" is not lost.
 *
 * A pasted chat is matched to the person who wrote it (phone, then Instagram handle, then an unambiguous name).
 * A known person gets any new details filled in; someone new is saved as a lead (potential customer).
 * Existing details are never overwritten: the owner's edits win over what a chat says.
 */
class LeadCapture
{
    /**
     * @param  bool  $force  Save even without a name or phone (the owner pressed "Save as customer").
     */
    public function capture(
        OrderChannel $channel,
        ?string $buyerName,
        ?string $phone,
        ?string $city,
        ?string $address,
        bool $force = false,
    ): ?Customer {
        $handle = self::instagramHandle($channel, $buyerName);
        $customer = $this->find($phone, $handle, $buyerName);

        if ($customer !== null) {
            $this->fillBlanks($customer, $phone, $handle, $city, $address, $channel);

            return $customer;
        }

        if ($buyerName === null && $phone === null && ! $force) {
            return null;
        }

        return Customer::create([
            'name' => $buyerName ?? __('Buyer from :channel', ['channel' => ucfirst($channel->value)]),
            'stage' => CustomerStage::Lead,
            'source_channel' => $channel,
            'phone' => $phone,
            'instagram_handle' => $handle,
            'city' => $city,
            'address' => $address,
            'last_contacted_at' => now(),
        ]);
    }

    /**
     * Everyone who writes to a connected Instagram or Facebook account becomes a customer at their first message, even
     * when Meta gives no name, and stays the same customer for the rest of the chat (later messages only fill blanks).
     */
    public function captureFromChat(ChatConversation $conversation, ?string $phone, ?string $city, ?string $address): ?Customer
    {
        $linked = $conversation->customer_id !== null ? Customer::query()->find($conversation->customer_id) : null;

        if ($linked !== null) {
            $this->fillBlanks($linked, $phone, self::instagramHandle($conversation->channel, $conversation->buyer_name), $city, $address, $conversation->channel);

            return $linked;
        }

        return $this->capture($conversation->channel, $conversation->buyer_name, $phone, $city, $address, force: true);
    }

    /**
     * Instagram chats are labelled with the buyer's handle ("nino.b_92"); other channels use display names.
     */
    public static function instagramHandle(OrderChannel $channel, ?string $buyerName): ?string
    {
        return $channel === OrderChannel::Instagram && $buyerName !== null && preg_match('/^[A-Za-z0-9._]{2,64}$/', $buyerName) === 1 ? $buyerName : null;
    }

    private function find(?string $phone, ?string $handle, ?string $buyerName): ?Customer
    {
        if ($phone !== null && ($customer = Customer::query()->where('phone', $phone)->first()) !== null) {
            return $customer;
        }

        if ($handle !== null && ($customer = Customer::query()->whereRaw('lower(instagram_handle) = ?', [mb_strtolower($handle)])->first()) !== null) {
            return $customer;
        }

        // A name alone only counts when exactly one person has it, so two different "Nino"s never merge.
        // It must also not contradict a phone the chat gave.
        if ($buyerName !== null && $handle === null) {
            $sameName = Customer::query()
                ->whereRaw('lower(name) = ?', [mb_strtolower(trim($buyerName))])
                ->when($phone !== null, fn ($query) => $query->whereNull('phone'))
                ->limit(2)
                ->get();

            if ($sameName->count() === 1) {
                return $sameName->first();
            }
        }

        return null;
    }

    private function fillBlanks(Customer $customer, ?string $phone, ?string $handle, ?string $city, ?string $address, OrderChannel $channel): void
    {
        $phoneIsFree = $phone !== null && ! Customer::query()->where('phone', $phone)->whereKeyNot($customer->getKey())->exists();

        $customer->fill(array_filter([
            // Someone added by hand who then writes in: the platform they wrote from is noted too.
            'source_channel' => $customer->source_channel === null ? $channel : null,
            'phone' => $customer->phone === null && $phoneIsFree ? $phone : null,
            'instagram_handle' => $customer->instagram_handle === null ? $handle : null,
            'city' => $customer->city === null ? $city : null,
            'address' => $customer->address === null ? $address : null,
        ], fn ($value): bool => $value !== null));

        $customer->last_contacted_at = now();
        $customer->save();
    }
}
