<?php

return [

    'auth' => [
        /* Ask for an email code when logging in from a device that is not trusted yet. */
        'login_code' => (bool) env('AUTH_LOGIN_CODE', true),

        'trusted_device_days' => (int) env('AUTH_TRUSTED_DEVICE_DAYS', 30),
        'trusted_device_cookie' => 'bos_device',

        /* One-time email codes */
        'code_ttl_minutes' => 5,
        'code_max_attempts' => 5,
        'code_resend_cooldown_seconds' => 60,
        'code_max_per_hour' => 5,

        /* Pending login (password OK, waiting for the email code) */
        'pending_login_ttl_minutes' => 10,

        /* Account lockout after repeated wrong passwords */
        'lockout_threshold' => 10,
        'lockout_minutes' => 15,

        'password_reset_ttl_minutes' => 60,
        'invite_ttl_days' => 7,
    ],

    'assistant' => [
        /* Seconds the AI assistant waits before answering, so a burst of messages gets one reply. */
        'reply_delay' => (int) env('ASSISTANT_REPLY_DELAY', 5),

        /* Claude answers buyers when ANTHROPIC_API_KEY is set; without it the rule-based assistant does. */
        'model' => env('ASSISTANT_MODEL', 'claude-haiku-5-5'),

        /* Checks a finished order only when the free checks in code find a problem (wrong product, size, stock or total). */
        'review_model' => env('ASSISTANT_REVIEW_MODEL', 'claude-sonnet-5-5'),

        /* ffmpeg, to look at a few frames of videos buyers send (screen recordings, shared reels). Without it videos are only kept. */
        'ffmpeg' => env('FFMPEG_BINARY', 'ffmpeg'),
    ],

    'stock' => [
        /* Stock at or below this counts as running low (product list badge and stock notifications). */
        'low_threshold' => 3,
    ],

];
