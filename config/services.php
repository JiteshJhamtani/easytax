<?php

return [

    'msg91' => [
        'enabled' => env('MSG91_GST_ENABLED', false),
        'key' => env('MSG91_AUTH_KEY'),
        'sender' => env('MSG91_WHATSAPP_NUMBER'),
        'template' => env('MSG91_GST_TEMPLATE'),
        'language' => env('MSG91_GST_LANGUAGE', 'en'),
    ],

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

    'cross_server' => [
        'secret' => env('CROSS_SERVER_SECRET'),
    ],

    'easytax' => [
        'external_secret' => env('EASYTAX_EXTERNAL_SECRET'),
        'drupal_webhook_url' => env('DRUPAL_WEBHOOK_URL'),
    ],

];
