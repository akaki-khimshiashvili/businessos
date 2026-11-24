<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PicksDemoShop;
use App\Enums\OrderChannel;
use App\Services\Chat\ChatIntake;
use App\Services\Chat\SampleChats;
use App\Support\Tenancy\CurrentShop;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('inbox:simulate {shop? : Shop id (defaults to the shop of whoever used the app last)} {--sample= : Sample key, e.g. order, size, price}')]
#[Description('Demo: a buyer chat "arrives" as if from Instagram/WhatsApp, so everyone in the shop gets a live notification')]
class SimulateIncomingChat extends Command
{
    use PicksDemoShop;

    public function handle(ChatIntake $intake, CurrentShop $currentShop): int
    {
        $shopId = $this->argument('shop');
        $shop = $this->demoShop($shopId);

        if ($shop === null) {
            $this->components->error('No shop found.');

            return self::FAILURE;
        }

        $samples = collect(SampleChats::all());
        $sample = $this->option('sample') !== null ? $samples->firstWhere('key', $this->option('sample')) : $samples->random();

        if ($sample === null) {
            $this->components->error('Unknown sample. Try one of: '.$samples->pluck('key')->implode(', '));

            return self::FAILURE;
        }

        $conversation = $currentShop->runAs($shop, fn () => $intake->receive($shop, $sample['transcript'], OrderChannel::from($sample['channel'])));

        $this->components->info("Chat #{$conversation->id} ({$sample['key']}) arrived in “{$shop->name}”.");

        return self::SUCCESS;
    }
}
