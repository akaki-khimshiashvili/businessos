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
        /* Any random string; the same value goes into the webhook settings in the Meta app dashboard. */
        'webhook_verify_token' => env('META_WEBHOOK_VERIFY_TOKEN'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
