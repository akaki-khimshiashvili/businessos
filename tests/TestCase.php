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
    }
}
