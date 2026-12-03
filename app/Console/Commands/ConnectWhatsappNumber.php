<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PicksDemoShop;
use App\Enums\ChannelProvider;
use App\Models\ChannelConnection;
use App\Models\Scopes\ShopScope;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

#[Signature('channels:whatsapp-number
    {phone_number_id : "Phone Number ID" from the Meta app (WhatsApp → API setup)}
    {business_account_id : "WhatsApp Business Account ID" (Messaging account ID) from the same page}
    {shop? : Shop id (defaults to the shop of whoever used the app last)}
    {--token= : An access token for the number (asked for when left out, so it stays out of the shell history)}')]
#[Description('Connect a WhatsApp number by hand, e.g. Meta\'s free test number, without Embedded Signup')]
class ConnectWhatsappNumber extends Command
{
    use PicksDemoShop;

    public function handle(): int
    {
        $shop = $this->demoShop($this->argument('shop'));

        if ($shop === null) {
            $this->components->error('No shop found.');

            return self::FAILURE;
        }

        // A token copied from the clipboard often carries a line break.
        $token = trim((string) ($this->option('token') ?: $this->secret('Access token')));
        $phoneNumberId = (string) $this->argument('phone_number_id');
        $businessAccountId = (string) $this->argument('business_account_id');
        $graph = Http::baseUrl('https://graph.facebook.com/'.config('services.meta.graph_version', 'v23.0'))->withToken($token)->acceptJson()->timeout(15);

        $number = $graph->get($phoneNumberId, ['fields' => 'display_phone_number,verified_name']);

        if ($number->failed()) {
            $this->components->error('Meta refused the token or the number: '.($number->json('error.message') ?? $number->body()));

            return self::FAILURE;
        }

        // The app gets this account's message webhooks.
        $subscribe = $graph->post("{$businessAccountId}/subscribed_apps");

        if ($subscribe->failed()) {
            $this->components->error('Could not subscribe to the account\'s messages: '.($subscribe->json('error.message') ?? $subscribe->body()));

            return self::FAILURE;
        }

        ChannelConnection::withoutGlobalScope(ShopScope::class)->updateOrCreate(
            ['provider' => ChannelProvider::Whatsapp, 'external_id' => $phoneNumberId],
            [
                'shop_id' => $shop->id,
                'business_account_id' => $businessAccountId,
                'name' => (string) ($number->json('verified_name') ?: $number->json('display_phone_number')),
                'username' => $number->json('display_phone_number'),
                'access_token' => $token,
                'token_expires_at' => null,
                'status' => ChannelConnection::STATUS_ACTIVE,
                'last_error' => null,
                'is_demo' => false,
            ],
        );

        $this->components->info("Connected {$number->json('display_phone_number')} to “{$shop->name}”. Messages sent to it now arrive in Chats.");

        return self::SUCCESS;
    }
}
