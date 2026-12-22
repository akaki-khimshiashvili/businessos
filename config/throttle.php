<?php

/*
| Request limits for the public and sign-in surfaces. The named limiters that use them live in AppServiceProvider.
|
| Per-IP limits read the proxy-aware client address ($request->ip(), see TRUSTED_PROXIES in .env.example): behind Caddy
| or a tunnel every visitor would otherwise share the proxy's address.
*/
return [
    'register' => [
        'per_minute_per_ip' => (int) env('REGISTER_MAX_PER_MINUTE_PER_IP', 10),
        'per_day_per_ip' => (int) env('REGISTER_MAX_PER_DAY_PER_IP', 15),
        /* Sign-up mails (the sign-in code) to one address: nobody can use the form to mail-bomb a third party. */
        'per_hour_per_email' => (int) env('REGISTER_MAX_PER_HOUR_PER_EMAIL', 3),
    ],

    /* Every page and form of the signed-in app and the public pages: a ceiling that normal use and polling never reach. */
    'web_per_minute' => (int) env('THROTTLE_WEB_PER_MINUTE', 240),

    'broadcast_auth_per_minute' => (int) env('THROTTLE_BROADCAST_AUTH_PER_MINUTE', 60),

    /* On top of the per-minute limit of each AI route: one person's hourly total across all AI features. */
    'ai_per_hour' => (int) env('THROTTLE_AI_PER_HOUR', 120),

    'admin_login' => [
        'per_minute_per_ip' => 5,
        'per_minute_per_ip_and_account' => 5,
    ],

    /* Wrong passwords. The lock is per account AND address, so a stranger cannot lock the owner out of their own address. */
    'login' => [
        /* Wrong passwords from one address for one account before that pair is locked (minutes: businessos.auth.lockout_minutes). */
        'pair_failures' => (int) env('LOGIN_PAIR_FAILURES', 10),
        /* Wrong passwords from one address across all accounts, within 15 minutes. */
        'ip_failures_per_15_minutes' => (int) env('LOGIN_IP_FAILURES', 40),
        /* Wrong passwords for one account from everywhere within an hour (a spread-out guessing attack) locks the account. */
        'account_failures_per_hour' => (int) env('LOGIN_ACCOUNT_FAILURES', 200),
    ],
];
