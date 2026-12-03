<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Stripe, Mailgun, SparkPost and others. This file provides a sane
    | default location for this type of information, allowing packages
    | to have a conventional place to find your various credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
    ],

    'ses' => [
        'key' => env('SES_KEY'),
        'secret' => env('SES_SECRET'),
        'region' => 'us-east-1',
    ],

    'sparkpost' => [
        'secret' => env('SPARKPOST_SECRET'),
    ],

    'stripe' => [
        'model' => App\Models\User::class,
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'api_endpoint' => env('GEMINI_API_ENDPOINT', 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions'),
        'model' => env('GEMINI_MODEL', 'gemini-3-flash-preview'),
        'max_completion_tokens' => (int) env('GEMINI_MAX_COMPLETION_TOKENS', 8192),
    ],

    'gemini_fallback' => [
        'api_key' => env('GEMINI_API_KEY_1'),
        'api_endpoint' => env('GEMINI_API_ENDPOINT_1'),
        'model' => env('GEMINI_MODEL_1'),
    ],

    // 專家工具「CBDB AIO Agent」入口頁的跳轉目標（外部獨立部署的服務）。
    // 只接受 http／https 絕對網址；其他值在 AioAgentController 會被視為未設定。
    // 見 docs/CBDB_AIO_AGENT_ENTRY_PLAN.md D-3。
    'cbdb_aio_agent' => [
        // 用 `?:` 而非 env() 的第二參數：`CBDB_AIO_AGENT_URL=`（空值）也退回預設網址，不會讓入口頁變成「尚未設定」。
        'url' => env('CBDB_AIO_AGENT_URL') ?: 'https://54-249-85-91.sslip.io/',
    ],

];
