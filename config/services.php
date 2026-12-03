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

    'enablebanking' => [
        'app_id' => env('ENABLEBANKING_APP_ID'),
        'private_key' => env('ENABLEBANKING_PRIVATE_KEY'),
        'private_key_path' => env('ENABLEBANKING_PRIVATE_KEY_PATH') ?: storage_path('app/private/enablebanking.pem'),
        'base_url' => env('ENABLEBANKING_BASE_URL', 'https://api.enablebanking.com'),
        'default_country' => strtoupper((string) env('ENABLEBANKING_DEFAULT_COUNTRY', 'FR')),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
