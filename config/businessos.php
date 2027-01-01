<?php

return [

    'auth' => [
        /* Ask for an email code when logging in from a device that is not trusted yet. */
        'login_code' => (bool) env('AUTH_LOGIN_CODE', true),

        /* The one test account Meta's app reviewers log in with: they cannot read our emails, so it is not asked for a
           login code. Leave empty when no review is running. */
        'reviewer_email' => env('AUTH_REVIEWER_EMAIL'),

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

    'posts' => [
        /* Translates a post's text when the owner asks on the New post page. A stronger model than the chats' one: the
           text goes out publicly, and Georgian from the small model needs correcting. About a cent a translation. */
        'translation_model' => env('POSTS_TRANSLATION_MODEL', 'claude-sonnet-5-5'),
    ],

    'profile_import' => [
        /* Reads a connected Instagram / Facebook account and website into a draft of the business's details when the owner
           presses the fetch button (a few times a month, so a stronger model is affordable). The owner reviews the draft
           before anything is saved. */
        'model' => env('PROFILE_IMPORT_MODEL', 'claude-sonnet-5-5'),
        /* How many fetches a business gets per calendar month, on its own clock. Only a read that ends in a draft counts. */
        'per_month' => 4,
    ],

    'assistant' => [
        /* Hours of silence after which a buyer's next message starts a fresh AI conversation: the assistant forgets the old
           messages and order (it must not bring up an earlier order). A conversation that keeps going is never cut. */
        'session_idle_hours' => (int) env('ASSISTANT_SESSION_IDLE_HOURS', 12),

        /* Seconds of quiet after the buyer's last message before the AI assistant answers, so one thought sent in several
           messages gets one reply. Someone who keeps writing is answered after reply_delay_max at the latest. */
        'reply_delay' => (int) env('ASSISTANT_REPLY_DELAY', 5),
        'reply_delay_max' => (int) env('ASSISTANT_REPLY_DELAY_MAX', 25),

        /* Version of the question a clinic's patient answers before the AI reads their chat, and of the page behind its link
           (ai-chat.md in resources/legal/en and /ka). Change it when what they agree to changes: everyone is then asked again. */
        'consent_version' => '2026-12-24',

        /* How many messages a day an owner can send their own assistant on the "Test your assistant" page, per shop. */
        'test_messages_per_day' => 20,

        /* Claude answers buyers when ANTHROPIC_API_KEY is set; without it the rule-based assistant does. */
        'model' => env('ASSISTANT_MODEL', 'claude-haiku-5-5'),

        /* Never writes to buyers (every reply is the model above). Only files questions the AI could not answer under a topic for the owner. */
        'review_model' => env('ASSISTANT_REVIEW_MODEL', 'claude-sonnet-5-5'),

        /* Looks at a buyer's photo or screenshot once, when its fingerprint matched no product photo: says what it shows
           and which product it is. The quick, cheap model (well under a cent a photo); videos are never sent. */
        'photo_model' => env('ASSISTANT_PHOTO_MODEL', 'claude-haiku-5-5'),

        /* Catalogs with up to this many products are sent to Claude whole with every reply. Bigger ones go as a short
           index (names and prices) plus the sizes, colors and stock of the products the chat is about: much cheaper. */
        'whole_catalog_up_to' => (int) env('ASSISTANT_WHOLE_CATALOG_UP_TO', 40),

        /* Most AI replies one buyer gets in one chat session (until the team presses "Finished") and in any 24 hours.
           Past either, the chat goes to the owner, so one buyer who keeps writing cannot run up the AI bill.
           A normal order takes about 8 replies. */
        'max_replies_per_session' => (int) env('ASSISTANT_MAX_REPLIES_PER_SESSION', 20),
        'max_replies_per_day' => (int) env('ASSISTANT_MAX_REPLIES_PER_DAY', 30),

        /* A second call to the same quick model that only corrects the Georgian of each reply (grammar, word forms, calques).
           It catches the last few slips, but its instructions are too short to be cached, so it roughly doubles what a
           Georgian reply costs. Off: the Georgian rules and example chats in the (cached) instructions plus the fixed
           corrections in GeorgianEditor::polish, which cost nothing extra. */
        'proofread_georgian' => (bool) env('ASSISTANT_PROOFREAD_GEORGIAN', false),

        /* Before an answer goes out, the quick model reads it once more and fixes what it got wrong (a missed question, a wrong
           price, broken Georgian). One more call with the same cached instructions; handovers are not checked. */
        'double_check' => (bool) env('ASSISTANT_DOUBLE_CHECK', true),

        /* An AI chat with more replies than this in one session goes to "Might need help", where the owner can check it,
           let the assistant carry on, take over, or block the buyer from AI replies. */
        'review_after_replies' => (int) env('ASSISTANT_REVIEW_AFTER_REPLIES', 6),

        /* The assistant stays quiet in a chat where someone from the team wrote within this many minutes, even after
           "Finished" (the buyer's "ok, thanks" is still part of their conversation with the person). */
        'person_quiet_minutes' => (int) env('ASSISTANT_PERSON_QUIET_MINUTES', 30),

        /* A chat left with the team (imported, or taken over) where nobody from the team has written for this many hours
           goes back to the assistant when the buyer writes again, so they are not left unanswered. 0 = never. Chats the
           assistant handed over on purpose (asked for a person, order to confirm, return, unsure, limits) stay with people. */
        'take_back_after_hours' => (int) env('ASSISTANT_TAKE_BACK_AFTER_HOURS', 4),

        /* What the team writes this soon after confirming the chat's order ("confirmed, thank you!") closes the sale:
           the assistant keeps the chat. 0 = any message from the team takes it over. */
        'after_confirm_minutes' => (int) env('ASSISTANT_AFTER_CONFIRM_MINUTES', 10),

        /* A buyer waiting for a person who sends this many messages without an answer (and every this many after)
           makes the team get a "keeps writing" alert. 0 (the default): off, the team is told once, when the chat becomes
           theirs. */
        'busy_buyer_every' => (int) env('ASSISTANT_BUSY_BUYER_EVERY', 0),

        /* A buyer who asked the assistant about an item and then went quiet gets one friendly reminder this many minutes
           after the last message: once per request, and only while Meta's 24-hour window is open. */
        'nudge_after_minutes' => (int) env('ASSISTANT_NUDGE_AFTER_MINUTES', 60),

        /* ffmpeg, to look at a few frames of videos buyers send (screen recordings, shared reels). Without it videos are only kept. */
        'ffmpeg' => env('FFMPEG_BINARY', 'ffmpeg'),
    ],

    /*
     * Subscription plans (see App\Enums\Plan). Prices per month in minor units (tetri / cents) for each currency (GEL, USD, EUR); "ai_replies" is how many replies the AI
     * assistant may send each calendar month (answers to buyers and "AI suggestion" drafts for the team; every one counts). Every plan has the whole app; bigger plans also allow more people on
     * the team ("team": besides the owner, null = no limit) and more AI ads advice each month ("ai_advice").
     * "products" is how many products a shop may have for sale at once (no key, as on clinic plans = no limit).
     * Starter is sized to be outgrown by a shop that sells every day, so Business is the plan most shops settle on.
     * "regular" is the price without the current sale (shown crossed out), per currency; null or equal to "price" means no sale. Only
     * show a regular price the shop will really pay once the sale ends.
     */
    'chats' => [
        /* A chat someone from the team took, but has not written in for this many hours, is free for everyone again. */
        'claim_hours' => (int) env('CHAT_CLAIM_HOURS', 12),
    ],

    'plans' => [
        'start' => ['price' => ['GEL' => 19900, 'USD' => 7500, 'EUR' => 6900], 'regular' => ['GEL' => 29000, 'USD' => 11000, 'EUR' => 10000], 'ai_replies' => 6000, 'products' => 60, 'team' => 2, 'ai_advice' => 1],
        'business' => ['price' => ['GEL' => 29900, 'USD' => 11900, 'EUR' => 10900], 'regular' => ['GEL' => 43000, 'USD' => 17000, 'EUR' => 16000], 'ai_replies' => 12000, 'products' => 150, 'team' => 5, 'ai_advice' => 4],
        'pro' => ['price' => ['GEL' => 49900, 'USD' => 19900, 'EUR' => 17900], 'regular' => ['GEL' => 72000, 'USD' => 29000, 'EUR' => 26000], 'ai_replies' => 20000, 'products' => 350, 'team' => null, 'ai_advice' => 8],

        /* Clinics: sized by bookable (active) doctors ("doctors"). Doctor logins never use "team" seats. No listed price:
           it is agreed with each clinic, and staff switch the plan on in the admin console. */
        'clinic_solo' => ['price' => null, 'regular' => null, 'ai_replies' => 4000, 'team' => 2, 'doctors' => 1, 'ai_advice' => 0, 'sms' => 1000],
        'clinic_practice' => ['price' => null, 'regular' => null, 'ai_replies' => 12000, 'team' => 4, 'doctors' => 4, 'ai_advice' => 0, 'sms' => 1000],
        'clinic_team' => ['price' => null, 'regular' => null, 'ai_replies' => 30000, 'team' => 10, 'doctors' => 10, 'ai_advice' => 0, 'sms' => 1000],
        'appointments_solo' => ['price' => ['GEL' => 9900, 'USD' => 3700, 'EUR' => 3500], 'regular' => null, 'ai_replies' => 3000, 'team' => 2, 'doctors' => 1, 'ai_advice' => 0, 'sms' => 1000],
        'appointments_team' => ['price' => ['GEL' => 14900, 'USD' => 5500, 'EUR' => 5300], 'regular' => null, 'ai_replies' => 5000, 'team' => 5, 'doctors' => 5, 'ai_advice' => 0, 'sms' => 1000],
        'appointments_studio' => ['price' => ['GEL' => 24900, 'USD' => 9300, 'EUR' => 8800], 'regular' => null, 'ai_replies' => 12000, 'team' => 10, 'doctors' => 10, 'ai_advice' => 0, 'sms' => 1000],
        'appointments_network' => ['price' => ['GEL' => 39900, 'USD' => 14900, 'EUR' => 14100], 'regular' => null, 'ai_replies' => 25000, 'team' => null, 'doctors' => 20, 'ai_advice' => 0, 'sms' => 1000],
        'clinic_center' => ['price' => null, 'regular' => null, 'ai_replies' => 70000, 'team' => null, 'doctors' => 25, 'ai_advice' => 0, 'sms' => 1000],

        /* AI responders: only answer questions in chats; priced by AI replies. No "products" or "doctors". */
        'responder_start' => ['price' => ['GEL' => 9900, 'USD' => 3900, 'EUR' => 3500], 'regular' => null, 'ai_replies' => 3000, 'team' => 2, 'ai_advice' => 0],
        'responder_standard' => ['price' => ['GEL' => 19900, 'USD' => 7900, 'EUR' => 6900], 'regular' => null, 'ai_replies' => 6000, 'team' => 4, 'ai_advice' => 0],
        'responder_plus' => ['price' => ['GEL' => 29900, 'USD' => 11900, 'EUR' => 10900], 'regular' => null, 'ai_replies' => 10000, 'team' => null, 'ai_advice' => 0],
    ],

    'billing' => [
        /* The plan a shop has until the owner picks one. */
        'default_plan' => env('BILLING_DEFAULT_PLAN', 'start'),
        'appointments_default_plan' => env('BILLING_APPOINTMENTS_DEFAULT_PLAN', 'appointments_team'),
        'clinic_default_plan' => env('BILLING_CLINIC_DEFAULT_PLAN', 'clinic_practice'),
        'responder_default_plan' => env('BILLING_RESPONDER_DEFAULT_PLAN', 'responder_standard'),

        /* A year paid at once costs this many months (two months free). */
        'yearly_months' => 10,

        /* The sale shown next to the crossed-out regular prices: its name and, optionally, its last day (Y-m-d). */
        'sale' => [
            'label' => 'Launch price',
            'ends_on' => env('BILLING_SALE_ENDS_ON'),
        ],

        /* New shops try this plan for free for "days" days, with "ai_replies" AI replies in all (not the plan's monthly
           number). When either runs out the AI pauses until a plan is bought; everything else keeps working. Owners
           are reminded "remind_days_before" days before the end. One trial per phone number when one is given (phone is optional). */
        'trial' => [
            'plan' => env('BILLING_TRIAL_PLAN', 'business'),
            'appointments_plan' => env('BILLING_APPOINTMENTS_TRIAL_PLAN', 'appointments_studio'),
            'clinic_plan' => env('BILLING_CLINIC_TRIAL_PLAN', 'clinic_team'),
            'responder_plan' => env('BILLING_RESPONDER_TRIAL_PLAN', 'responder_plus'),
            'days' => (int) env('BILLING_TRIAL_DAYS', 14),
            'ai_replies' => (int) env('BILLING_TRIAL_AI_REPLIES', 4000),
            'remind_days_before' => 3,
        ],

        /* A pack of extra AI replies on top of the plan: used once the month's replies run out, and never expire. */
        'top_up' => ['ai_replies' => 2000, 'price' => ['GEL' => 2500, 'USD' => 900, 'EUR' => 900]],

        /* With a paid plan running and AI replies left, the next plan can be bought this many days before it ends (it
           starts when the current one ends). Once the month's AI replies run out, a new plan can start right away. */
        'next_plan_days' => 7,

        /* With Flitt configured (services.flitt) owners pay at Flitt's checkout. Without it, owners can switch plans and
           add replies for free only where BILLING_SELF_SERVE=true is set explicitly (local and test machines); it is off by
           default, whatever APP_ENV is, so a mis-set environment never gives plans away. A server without Flitt shows
           the plans with "coming soon". */
        'self_serve' => (bool) env('BILLING_SELF_SERVE', false),

        /* The saved card is charged this many hours before the paid period ends, so a declined card can be retried
           before the AI stops. */
        'renew_hours_before' => 72,

        /* Failed renewals are retried daily. The AI stops when the paid period ends unpaid (the rest of the app keeps
           working); after this many failures retrying stops and the subscription expires. */
        'renewal_attempts' => 4,

        /* The owner can refund their last payment in full, by themselves, for this many hours after paying. */
        'refund_hours' => 24,

        /* Held on the card (minor units) while it is being saved; Flitt releases it by itself. */
        'card_check_amount' => 100,
    ],

    /*
     * Alerts to the operators (App\Services\Health\Alerter): by email to every admin plus ALERT_EMAILS, and by
     * Telegram when services.telegram is set. Sent right away (not queued).
     */
    'alerts' => [
        'emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('ALERT_EMAILS', ''))))),
        /* At most this many alert messages an hour; past it, one "too many alerts" note and the rest only in the console. */
        'max_per_hour' => 30,
        /* Share of requests failing with a server error (last 15 minutes) that raises an alert. */
        'error_rate_percent' => 5,
        /* Average page time (last 15 minutes) that raises a "slow" alert, in ms. */
        'slow_average_ms' => 2000,
        /* Wrong console passwords or codes within 15 minutes that raise a security alert. */
        'admin_login_failures' => 5,
    ],

    /* The admin console: signed out after this many minutes without activity. */
    'admin' => [
        'idle_minutes' => (int) env('ADMIN_IDLE_MINUTES', 60),
    ],

    /* The admin panel's health page: grouped app errors and per-minute web traffic. */
    'health' => [
        'record_errors' => (bool) env('HEALTH_RECORD_ERRORS', true),
        'record_requests' => (bool) env('HEALTH_RECORD_REQUESTS', true),
        /* Traffic per minute is kept this many days. */
        'metrics_days' => 14,

        /* Where the health check looks for Reverb: this machine, or "reverb" (its own container) in the Docker stack. */
        'reverb_host' => env('REVERB_HEALTH_HOST', '127.0.0.1'),

        /* Secret part of the status URL for an outside uptime monitor (/status/{token}); empty turns the URL off. */
        'status_token' => env('HEALTH_STATUS_TOKEN'),

        /* Log lines in the admin Logs page are kept this many days (the log files have their own rotation). */
        'log_days' => (int) env('LOG_DATABASE_DAYS', 14),
    ],

    'help' => [
        /* "Ask AI" in the help center (HelpAiSearch): the cheapest model, about $0.0002 a search. */
        'search_model' => env('HELP_SEARCH_MODEL', 'claude-haiku-5-5'),

        /* The chat assistant inside the app (AppAssistant): under a cent a question. */
        'assistant_model' => env('HELP_ASSISTANT_MODEL', 'claude-haiku-5-5'),
        /* Most questions one shop can ask it in a day, so nobody can run up the AI bill. */
        'assistant_daily_limit' => (int) env('HELP_ASSISTANT_DAILY_LIMIT', 60),
    ],

    'website' => [
        /* Owners can upload a logo for their website. Off for now: the website shows the shop's name. */
        'logo_upload' => (bool) env('WEBSITE_LOGO_UPLOAD', false),
    ],

    'booking' => [
        /* A visit's kept chat (Booking chats in a clinic's menu) is deleted this many days after the visit ends. */
        'chat_kept_days_after_visit' => 2,

        /* Most bookings made through a clinic's public page (or its website) in an hour; more are told to try later.
           Stops someone filling a calendar with fake bookings. */
        'public_per_hour' => (int) env('BOOKING_PUBLIC_PER_HOUR', 40),

        /* A booking made on a website or the booking page is not real until the patient enters the code texted to their
           number. Until then its time is held; after this many minutes it is cancelled and the time is free again. */
        'verification_minutes' => (int) env('BOOKING_VERIFICATION_MINUTES', 5),
        'verification_max_attempts' => 5,
        'verification_max_resends' => 2,
        // How long before another code may be asked for; 0 lets it be asked for at once. The resends stay limited above.
        'verification_resend_seconds' => (int) env('BOOKING_VERIFICATION_RESEND_SECONDS', 0),
    ],

    'stock' => [
        /* Stock at or below this counts as running low (product list badge and stock notifications). */
        'low_threshold' => 3,
    ],

    /*
     * Messages the app sends to buyers by itself (order reminders, "it is back in stock") go out only between these
     * hours, Tbilisi time: never at night. Anything due at night waits for the morning.
     */
    'followups' => [
        'day_starts' => (int) env('FOLLOWUPS_DAY_STARTS', 10),
        'day_ends' => (int) env('FOLLOWUPS_DAY_ENDS', 21),
    ],

    /*
     * What Claude charges, in US dollars per million tokens (Anthropic's list prices), so every call's cost is recorded
     * (AiUsageMeter, see `php artisan ai:usage`). "cache_write" is for 5-minute cache entries; output includes thinking.
     * A model missing here is recorded with its tokens and a cost of 0.
     */
    'ai_prices' => [
        'claude-haiku-5-5' => ['input' => 0.10, 'cache_write' => 0.125, 'cache_read' => 0.01, 'output' => 0.50],
        'claude-sonnet-5-5' => ['input' => 2.00, 'cache_write' => 2.50, 'cache_read' => 0.10, 'output' => 10.00],
        'claude-sonnet-5' => ['input' => 2.00, 'cache_write' => 2.50, 'cache_read' => 0.20, 'output' => 10.00],
        'claude-opus-5-5' => ['input' => 4.00, 'cache_write' => 5.00, 'cache_read' => 0.20, 'output' => 20.00],
    ],

    /*
     * "What to do next" advice in Analytics (ShopAdvisor): Claude reads the shop's ads, sales, stock and buyers and
     * writes a few concrete steps. Without ANTHROPIC_API_KEY, or when Claude fails, simple rules write them. The AI
     * writes a shop's advice at most as many times per calendar month (Tbilisi time) as the plan's "ai_advice": when the
     * owner asks, and once by itself when ads are first added. Advice written by the rules does not count.
     */
    'advisor' => [
        'model' => env('ADVISOR_MODEL', 'claude-opus-5-5'),
        'effort' => env('ADVISOR_EFFORT', 'medium'),
        // Puts the advice into the app's other language (see AdviceTranslator): the small model, a fraction of a cent each.
        'translation_model' => env('ADVISOR_TRANSLATION_MODEL', 'claude-haiku-5-5'),
    ],

    /*
     * Direct messages to people who comment under a shop's posts (App\Services\Comments).
     */
    'comments' => [
        /* Seconds before a comment gets its direct message, so two comments in a row are answered together. */
        'reply_delay' => 8,
    ],

    /*
     * How likely buyers of an online shop are to order (App\Services\Leads). Points are in LeadRanker.
     */
    'leads' => [
        /* From this score (0-100) a buyer is hot, and warm. */
        'hot' => 60,
        'warm' => 25,
        /* Days of silence after which what a buyer showed counts half, by what the shop sells. */
        'half_life_days' => [
            'clothing' => 3, 'shoes' => 3, 'cosmetics' => 4, 'jewelry' => 5, 'electronics' => 5, 'food' => 1, 'home' => 10, 'other' => 4,
        ],
        /* Someone who writes after this many days of silence is judged from the start. */
        'new_after_days' => ['default' => 7, 'jewelry' => 14, 'electronics' => 14, 'home' => 21],
        /* Answered and silent for this long: "Went quiet". */
        'quiet_after_hours' => ['default' => 48, 'food' => 24, 'electronics' => 72, 'home' => 96],
        /* The lists show people who wrote within this many days. */
        'list_days' => 30,
        /* An answer later than this may be why the buyer left. */
        'late_answer_hours' => 12,
    ],

    /*
     * Insights (products and customers). A buyer whose last order is within active_days is active (new, returning or
     * loyal from loyal_orders orders); after that they are slipping away, and lost after lost_after_days.
     */
    'insights' => [
        'active_days' => 45,
        'lost_after_days' => 90,
        'loyal_orders' => 3,
        /* "Not sold lately": in stock, but no order for this many days. */
        'unsold_days' => 30,
        /* "Lots of interest, few sales" needs at least this many website views + chats about the product. */
        'interest_min' => 5,
    ],

    /*
     * Privacy Policy, Terms, the data processing agreement and data deletion. The documents in resources/legal read
     * these values, and the clean-up jobs (routes/console.php) delete data on exactly these schedules, so what the
     * documents promise is what the app does.
     */
    'legal' => [
        /* Bump when a document changes in substance: new accounts record the version they accepted. */
        'version' => '2027-01-01',

        /* Who runs the service (the data processor, and the controller for account data). Fill in before launch. */
        'operator' => [
            'name' => env('LEGAL_OPERATOR_NAME'),
            'id_code' => env('LEGAL_OPERATOR_ID_CODE'),
            'address' => env('LEGAL_OPERATOR_ADDRESS'),
            'email' => env('LEGAL_CONTACT_EMAIL'),
        ],

        /* Where the app and its database run (named in the Privacy Policy). */
        'hosting' => env('LEGAL_HOSTING', 'a cloud provider in the European Union'),

        'retention' => [
            /* The messages, photos and contact details of a chat with no new message for this long are deleted. */
            'chat_days' => 7,
            /* The empty record left of such a chat (for statistics), unanswered questions and help chats. */
            'chat_months' => 24,
            /* Notifications in the bell. */
            'notification_days' => 180,
            /* The sign-in and security log. */
            'security_log_months' => 12,
            /* Login codes and password reset links, after they expire. */
            'auth_code_hours' => 24,
            /* Background tasks that failed (they may hold a message being processed). */
            'failed_job_days' => 30,
            /* Product import files that were uploaded but never imported. */
            'abandoned_import_days' => 7,
            /* Records of Meta data deletion requests (kept so the status page works). */
            'deletion_request_months' => 12,
            /* Backups roll over in this many days: deleted data is gone from backups after it. */
            /* Text messages to clients (number, delivery status) are deleted this many days after they were made. */
            'sms_days' => 30,
            /* Visits (with the client's name, number and notes) are deleted this many days after they took place; only the
               numbers of each day are kept and, in a clinic, the service, the day and the doctor in the patient's history. */
            'visit_days' => 30,
            'backup_days' => 30,
        ],
    ],

];
