<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // SMS OTP delivery in production (local/testing use the mock code 123456).
    'semaphore' => [
        'key' => env('SEMAPHORE_API_KEY'),
        'sender' => env('SEMAPHORE_SENDER_NAME', 'iTrike'),
        // Comma-separated numbers that may be texted. Empty texts anyone. Set it on staging, so
        // a test server can never text a real passenger or driver.
        'allowed_numbers' => env('SMS_ALLOWED_NUMBERS', ''),
    ],

    // Phase 21: texts to the iPasada number ("SAKAY BAY1 City Hall") arrive at POST /api/v1/sms/inbound
    // with this secret in the X-Webhook-Secret header (never in the URL). Empty keeps book-by-text
    // switched off until a number or shortcode is set up.
    'sms_inbound' => [
        'secret' => env('SMS_INBOUND_SECRET'),
    ],

    // Firebase Cloud Messaging (HTTP v1). FCM_CREDENTIALS is the path to the service-account JSON file.
    'fcm' => [
        'project_id' => env('FCM_PROJECT_ID'),
        'credentials' => env('FCM_CREDENTIALS'),
    ],

    // Public live-tracking page sent in SOS texts (Task 7.2): {base_url}/{share_token}.
    'tracking' => [
        'base_url' => env('TRACKING_BASE_URL', 'https://itrike.ph/track'),
    ],

    // In-app updates (Task 9.7): HMAC secret for X-Hub-Signature-256 on the GitHub release webhook.
    'github' => ['release_webhook_secret' => env('GITHUB_RELEASE_WEBHOOK_SECRET')],

    // GCash / Maya payment webhooks (Task 6.5): HMAC-SHA256 secrets for X-Signature over "X-Timestamp.body".
    'payments' => [
        'gcash' => ['webhook_secret' => env('GCASH_WEBHOOK_SECRET')],
        'maya' => ['webhook_secret' => env('MAYA_WEBHOOK_SECRET')],

        // Phase 33: the online gateway (docs/PAYMENTS.md). Empty keys mean GCash/Maya are off.
        'gateway' => env('PAYMENTS_GATEWAY', 'paymongo'),
        'paymongo' => ['secret_key' => env('PAYMONGO_SECRET_KEY'), 'webhook_secret' => env('PAYMONGO_WEBHOOK_SECRET')],
        'xendit' => ['secret_key' => env('XENDIT_SECRET_KEY'), 'callback_token' => env('XENDIT_CALLBACK_TOKEN')],
    ],

    // Phase 39.5: masked calls (App\Services\MaskedCallService). Driver: log | twilio; blank = Call button off.
    // Phase 41.5: the store pages the update popup opens. The App Store links exist only once
    // Apple has given each app its id (https://apps.apple.com/ph/app/ipasada/id123...).
    'app_stores' => [
        'customer' => [
            'play' => env('PLAY_STORE_URL_CUSTOMER', 'https://play.google.com/store/apps/details?id=ph.itrike.customer'),
            'app_store' => env('APP_STORE_URL_CUSTOMER'),
        ],
        'rider' => [
            'play' => env('PLAY_STORE_URL_RIDER', 'https://play.google.com/store/apps/details?id=ph.itrike.rider'),
            'app_store' => env('APP_STORE_URL_RIDER'),
        ],
    ],

    'calls' => [
        'driver' => env('CALLS_DRIVER', ''),
        'from' => env('CALLS_FROM_NUMBER'),
        'twilio_sid' => env('TWILIO_ACCOUNT_SID'),
        'twilio_token' => env('TWILIO_AUTH_TOKEN'),
    ],

    // Booking origin reverse geocoding (Task 5.3). Driver: toda (offline, default) | nominatim.
    'geocoder' => [
        'driver' => env('GEOCODER_DRIVER', 'toda'),
        'url' => env('GEOCODER_URL', 'https://nominatim.openstreetmap.org'),
    ],

    // eKYC vendor (see App\Services\Kyc\HttpKycProvider). Driver: fake | http; blank picks fake locally.
    'kyc' => [
        'driver' => env('KYC_DRIVER'),
        'url' => env('KYC_API_URL'),
        'key' => env('KYC_API_KEY'),
        // Pre-shift selfie check at the terminal (Task 4.2).
        'face_match_url' => env('KYC_FACE_MATCH_URL'),
    ],

    // AI check of TODA application papers (App\Services\DocumentCheck). Driver: claude | fake (tests) | off.
    // Blank turns it on when ANTHROPIC_API_KEY is set, and off otherwise.
    'document_check' => [
        'driver' => match (env('DOCUMENT_CHECK_DRIVER')) {
            'off' => null,
            null, '' => env('ANTHROPIC_API_KEY') ? 'claude' : null,
            default => env('DOCUMENT_CHECK_DRIVER'),
        },
        'model' => env('DOCUMENT_CHECK_MODEL', 'claude-opus-5-5'),
        // low | medium | high. Thinking is billed as output, so higher effort costs more per check.
        'effort' => env('DOCUMENT_CHECK_EFFORT', 'medium'),
        // The automatic check goes through the Message Batches API at half price (results within the hour, usually).
        'batch' => (bool) env('DOCUMENT_CHECK_BATCH', true),
        // At most this many automatic checks per day (0 = no cap); the admin's button is not capped.
        'daily_limit' => (int) env('DOCUMENT_CHECK_DAILY_LIMIT', 30),
    ],

];
