<?php

namespace App\Console\Commands;

use App\Models\Shop;
use App\Models\SmsMessage;
use App\Models\SmsUsage;
use App\Services\Sms\Segments;
use App\Services\Sms\SmsProvider;
use App\Support\SmsNumber;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sms:test {phone : A Georgian mobile number} {--text= : What to send} {--shop= : The shop id the test is recorded under (the first shop by default)} {--force : Do not ask first}')]
#[Description('Send one text message through the configured provider, to check the setup')]
class SmsTest extends Command
{
    public function handle(SmsProvider $provider): int
    {
        if (! config('services.sms.enabled')) {
            $this->components->error('Text messages are switched off: set SMS_ENABLED=true first.');

            return self::FAILURE;
        }

        $number = SmsNumber::forGeorgia((string) $this->argument('phone'));

        if ($number === null) {
            $this->components->error('That is not a Georgian mobile number (+995 5XX XXX XXX).');

            return self::FAILURE;
        }

        $text = (string) ($this->option('text') ?: 'BusinessOS test message');
        $shop = $this->option('shop') !== null ? Shop::query()->find((int) $this->option('shop')) : Shop::query()->orderBy('id')->first();

        if ($shop === null) {
            $this->components->error('There is no shop to record the test under.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm("Send a real text message to {$number} using the '".config('services.sms.driver')."' driver?")) {
            return self::SUCCESS;
        }

        $result = $provider->send((string) $number, $text);

        SmsMessage::withoutGlobalScopes()->create([
            'shop_id' => $shop->id,
            'kind' => 'test',
            'phone' => (string) $number,
            'text' => null,
            'length' => Segments::length($text),
            'segments' => Segments::count($text),
            'status' => $result->accepted ? 'sent' : 'failed',
            'provider_id' => $result->providerId,
            'error' => $result->error,
            'sent_at' => $result->accepted ? now() : null,
        ]);

        if ($result->accepted) {
            SmsUsage::adjust($shop->id, SmsUsage::monthOf($shop, now()), Segments::count($text), 1);
        }

        if (! $result->accepted) {
            $this->components->error('The provider did not take it: '.$result->error);

            return self::FAILURE;
        }

        $this->components->info('Sent. Provider id: '.($result->providerId ?? '(none)'));

        return self::SUCCESS;
    }
}
