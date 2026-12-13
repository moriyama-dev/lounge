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

    /*
     * サブスクの自動引き落とし。鍵は .env にだけ置く（CLAUDE.md §2-3）。
     * secret が空なら Stripe 連携は無効（デモ・ローカル）で、支払い登録ボタンは出さない。
     */
    'stripe' => [
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        'currency' => env('STRIPE_CURRENCY', 'cad'),
        // カスタマーポータルの設定 id（bpc_...）。空ならダッシュボードの既定の設定。
        'portal_configuration' => env('STRIPE_PORTAL_CONFIGURATION'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Cloudflare Turnstile（ログイン画面の「ログインできないとき」「パスワードを忘れた」の bot 避け）。
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
    ],

    /*
     * SNS Service（別のアプリ）への入口（App\Services\SnsServiceLaunch）。
     * secret は SNS Service 側の設定と同じ値（32 文字以上）。空なら入口は無効で、ボタンも出さない。
     * デモは資格情報を公開しているので、デモの .env には入れない。
     */
    'sns_service' => [
        'url' => env('SNS_SERVICE_URL'),
        'secret' => env('SNS_SERVICE_SSO_SECRET'),
    ],

];
