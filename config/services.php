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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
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

    'google_tts' => [
        'key' => env('GOOGLE_TTS_API_KEY'),
    ],

    // Printed customer bills are emailed here (comma separated). Override with BILL_EMAIL_TO in .env
    'bill_copy' => [
        'to' => env('BILL_EMAIL_TO', 'nethmavilhan2005@gmail.com,thrcorner@gmail.com,shanthatrdrs@outlook.com'),
    ],

    // The day end report (Process Day) is emailed here (comma separated). Override with DAY_END_EMAIL_TO in .env
    'day_end_report' => [
        'to' => env('DAY_END_EMAIL_TO', 'nethmavilhan2005@gmail.com,thrcorner@gmail.com,shanthatrdrs@outlook.com'),
    ],

    // Shown at the start of every email subject. Override with SHOP_NAME in .env
    'shop_name' => env('SHOP_NAME', 'Shantha Traders'),

];
