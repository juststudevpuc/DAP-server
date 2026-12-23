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

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'chat_id' => env('TELEGRAM_CHAT_ID'),
    ],

    'telegram_backup' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN_BACKUP'),
        'webhook_secret' => env('BACKUP_TELEGRAM_WEBHOOK_SECRET'),
        'admin_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('BACKUP_TELEGRAM_ADMIN_IDS', ''))))),
        'channel_id' => env('BACKUP_TELEGRAM_CHANNEL_ID', env('TELEGRAM_CHAT_ID')),
    ],

    'backup_github' => [
        'token' => env('BACKUP_GITHUB_TOKEN'),
        'repository' => env('BACKUP_GITHUB_REPOSITORY', 'juststudevpuc/DAP-server'),
        'ref' => env('BACKUP_GITHUB_REF', 'main'),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
        'fallback_models' => array_filter(array_map('trim', explode(',', env('GEMINI_FALLBACK_MODELS', 'gemini-3.1-flash-lite')))),
        'timeout' => (int) env('GEMINI_TIMEOUT', 60),
        'connect_timeout' => (int) env('GEMINI_CONNECT_TIMEOUT', 10),
    ],

    'ai_analyze' => [
        'default_mode' => env('AI_ANALYZE_DEFAULT_MODE', 'discuss'),
        'retrieval_confidence_threshold' => (float) env('AI_ANALYZE_CONFIDENCE_THRESHOLD', 0.25),
        'max_policy_chunks' => (int) env('AI_ANALYZE_MAX_POLICY_CHUNKS', 8),
        'max_files' => (int) env('AI_ANALYZE_MAX_FILES', 5),
        'max_file_kb' => (int) env('AI_ANALYZE_MAX_FILE_KB', 5120),
        'max_file_chars' => (int) env('AI_ANALYZE_MAX_FILE_CHARS', 20000),
        'max_attachment_chars' => (int) env('AI_ANALYZE_MAX_ATTACHMENT_CHARS', 40000),
    ],

];
