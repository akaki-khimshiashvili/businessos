<?php

namespace App\Console\Commands;

use App\Enums\BusinessType;
use App\Enums\CustomerStage;
use App\Enums\LeadLevel;
use App\Models\ChatConversation;
use App\Models\Customer;
use App\Models\Lead;
use App\Models\Shop;
use App\Services\Leads\ShopLeads;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Leads cool down as buyers stay silent. --rebuild is for the first run: it reads the chats that are still kept, and
 * people marked hot or warm before leads were kept, whose chat is gone, become cold.
 */
#[Signature('leads:refresh {--rebuild : Read the chats that have no lead yet first} {--shop= : Only this shop id}')]
#[Description('Judge every open lead of online shops again: silent buyers cool down')]
class RefreshLeads extends Command
{
    public function handle(CurrentShop $currentShop, ShopLeads $leads): int
    {
        $count = 0;

        Shop::query()
            ->where('business_type', BusinessType::Shop)
            ->when($this->option('shop') !== null, fn ($query) => $query->whereKey((int) $this->option('shop')))
            ->eachById(function (Shop $shop) use ($currentShop, $leads, &$count): void {
                $currentShop->runAs($shop, function () use ($shop, $leads, &$count): void {
                    if ($this->option('rebuild')) {
                        $this->rebuild($leads);
                    }

                    // Nothing left to fade once the score is 0, unless they still wait for an answer.
                    Lead::query()->open()
                        ->where(fn ($query) => $query->where('score', '>', 0)->orWhereNotNull('waiting_since'))
                        ->eachById(function (Lead $lead) use ($leads, $shop, &$count): void {
                            $leads->refresh($lead, $shop->type());
                            $count++;
                        }, 200);
                });
            });

        $this->components->info("Refreshed {$count} lead(s).");

        return self::SUCCESS;
    }

    private function rebuild(ShopLeads $leads): void
    {
        ChatConversation::query()->withWords()
            ->whereNotNull('customer_id')
            ->whereNotIn('customer_id', Lead::query()->select('customer_id'))
            ->eachById(fn (ChatConversation $conversation) => $leads->readChat($conversation), 100);

        // Without events: this is a change in how leads are kept, not something that happened with the person.
        Customer::query()
            ->where('stage', CustomerStage::Lead)
            ->where('lead_by_person', false)
            ->whereIn('lead_level', [LeadLevel::Hot, LeadLevel::Warm])
            ->whereNotIn('id', Lead::query()->select('customer_id'))
            ->toBase()
            ->update(['lead_level' => LeadLevel::Cold->value]);
    }
}
