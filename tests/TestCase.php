<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // No test talks to the real world (Telegram, Flitt, Meta, Claude): every outside call must be faked, or it fails.
        Http::preventStrayRequests();
        config(['services.telegram.bot_token' => null, 'services.telegram.alert_chat_id' => null]);
        // Never a real text message from a test, whatever the developer's .env says.
        config(['services.sms.enabled' => false, 'services.sms.driver' => 'log', 'services.sms.ubill.key' => null, 'services.sms.ubill.brand_id' => null]);
    }
}
