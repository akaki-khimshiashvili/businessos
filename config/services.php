<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
     * Meta (Facebook Messenger + Instagram messaging). One Meta app with two products:
     * "Messenger" (Facebook Login, Page tokens) and "Instagram API with Unified Login" (same app id/secret, plus a login configuration).
     */
    /* Claude, for the AI assistant that answers buyers (see businessos.assistant). */
    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
    ],

    'meta' => [
        'graph_version' => env('META_GRAPH_VERSION', 'v23.0'),
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        /* "Instagram API with Unified Login": the login configuration's id (Use cases → Instagram → API setup with Unified login). */
        'instagram_config_id' => env('META_INSTAGRAM_CONFIG_ID'),
        /* Optional: a "Facebook Login for Business" configuration for Pages (user access token, with the Pages messaging
           permissions). When set, connecting Facebook uses it instead of asking for the permissions directly. */
        'facebook_config_id' => env('META_FACEBOOK_CONFIG_ID'),
        /* WhatsApp Embedded Signup: a "Facebook Login for Business" configuration of the WhatsApp Embedded Signup kind,
           with whatsapp_business_management and whatsapp_business_messaging. Without it WhatsApp cannot be connected. */
        'whatsapp_config_id' => env('META_WHATSAPP_CONFIG_ID'),
        /* Optional: a "Facebook Login for Business" configuration for the Ads page. It must ask for ads_read,
           business_management, pages_show_list and pages_read_engagement (see MetaAdsClient::SCOPES). Without it the
           permissions are asked for directly. */
        'ads_config_id' => env('META_ADS_CONFIG_ID'),
        /* Any random string; the same value goes into the webhook settings in the Meta app dashboard. */
        'webhook_verify_token' => env('META_WEBHOOK_VERIFY_TOKEN'),
    ],

    /*
     * Shopify: a public (unlisted) app created in the Shopify Dev Dashboard. Owners connect their own store with OAuth, then
     * its products are imported. App URL / redirect URL: APP_URL/settings/channels/shopify/callback; webhooks (including the
     * mandatory privacy ones): APP_URL/webhooks/shopify.
     */
    'shopify' => [
        'client_id' => env('SHOPIFY_CLIENT_ID'),
        'client_secret' => env('SHOPIFY_CLIENT_SECRET'),
        'api_version' => env('SHOPIFY_API_VERSION', '2026-10'),
        'scopes' => env('SHOPIFY_SCOPES', 'read_products,write_products,read_inventory,write_inventory,read_locations,read_orders,write_orders,read_merchant_managed_fulfillment_orders,write_merchant_managed_fulfillment_orders,read_third_party_fulfillment_orders'),
    ],

    /*
     * Flitt (flitt.com): card payments for BusinessOS plans and AI reply top-ups. Test merchant: id 1549901, key "test".
     * The first payment saves the card (rectoken); renewals charge it host-to-host, which Flitt must enable on a live
     * merchant. Callbacks come from the listed IPs; leave callback_ips empty to accept any (signature is always checked).
     */
    'flitt' => [
        'merchant_id' => env('FLITT_MERCHANT_ID'),
        'secret_key' => env('FLITT_SECRET_KEY'),
        'base_url' => env('FLITT_BASE_URL', 'https://pay.flitt.com'),
        'callback_ips' => array_filter(explode(',', (string) env('FLITT_CALLBACK_IPS', ''))),
    ],

    /*
     * Netlify hosts the shops' own websites ({name}.netlify.app) when a personal access token is set
     * (User settings → Applications → Personal access tokens). Without it the websites are pages of this app (/s/{name}).
     */
    'netlify' => [
        'token' => env('NETLIFY_AUTH_TOKEN'),
    ],

    /* Optional: operator alerts to Telegram (a bot from @BotFather, and the chat it should write to). */
    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'alert_chat_id' => env('TELEGRAM_ALERT_CHAT_ID'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'onway' => [
        'base_url' => env('ONWAY_API_URL', 'https://onway.ge/index.php'),
    ],

    'turnstile' => [
        'enabled' => env('TURNSTILE_ENABLED', true),
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret' => env('TURNSTILE_SECRET_KEY'),
        'expected_hosts' => array_filter(array_map('trim', explode(',', (string) env('TURNSTILE_EXPECTED_HOSTS', '')))),
    ],

    /*
     * Text messages (SMS) to clients about their bookings. Nothing is sent unless SMS_ENABLED is true. The driver is
     * "log" (writes to the Laravel log only) or "ubill" (UBill.ge, needs the key and the approved brand id).
     */
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
        'enabled' => (bool) env('SMS_ENABLED', false),
        // All shops together a day: a bug or abuse cannot burn the credit.
        'max_per_month' => (int) env('SMS_MAX_PER_MONTH', 0),
        // Booking codes to all shops together a day: caps what abuse of the public booking page can cost. 0 = no limit.
        'max_verifications_per_day' => (int) env('SMS_MAX_VERIFICATIONS_PER_DAY', 300),
        // One shop's share of those a day, so abuse of one booking page cannot stop the others. 0 = no limit.
        'max_verifications_per_shop_per_day' => (int) env('SMS_MAX_VERIFICATIONS_PER_SHOP_PER_DAY', 100),
        // The operators are alerted when the provider balance drops below this many messages.
        'low_balance' => (int) env('SMS_LOW_BALANCE', 200),
        'ubill' => [
            'key' => env('UBILL_API_KEY'),
            'brand_id' => env('UBILL_BRAND_ID'),
            // false: transactional messages, sent even to numbers on the provider's stop list.
            'stop_list' => (bool) env('UBILL_STOP_LIST', false),
            'base_url' => env('UBILL_BASE_URL', 'https://api.ubill.dev/v1'),
        ],
    ],

];
