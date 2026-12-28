<?php

use App\Services\SmsByClient;

return [
    'euroterm' => [
        'username' => env('EUROTERM_USERNAME', ''),
        'password' => env('EUROTERM_PASSWORD', ''),
        'pause_ms' => 1000,
    ],

    'evropochta' => [
        'token' => env('EVROPOCHTA_API_TOKEN'),
        'checkout_enabled' => (bool) env('EVROPOCHTA_CHECKOUT_ENABLED', true),
        'checkout_origin' => (int) env('EVROPOCHTA_CHECKOUT_ORIGIN', 70132840), // ОПС №612, Минск, ул. Селицкого, 87
        // Shown to buyers as the fixed sending branch (read-only).
        'checkout_origin_label' => env('EVROPOCHTA_CHECKOUT_ORIGIN_LABEL', 'Минск, ул. Селицкого, 87, отделение №612'),
    ],
    'vam_express' => [
        'terminal_address' => env('VAM_EXPRESS_TERMINAL_ADDRESS', 'г. Минск, ул. Западная, 19а'),
    ],
    'accounting' => [
        'email' => env('ACCOUNTING_EMAIL', 'buh-sbg@yandex.ru'),
    ],
    'belarus_taxpayer_registry' => [
        'url' => env('BELARUS_TAXPAYER_REGISTRY_URL', 'http://grp.nalog.gov.by/api/grp-public/data'),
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

    'turnstile' => [
        'enabled' => env('FORM_TURNSTILE_ENABLED', false),
        'site_key' => env('TURNSTILE_SITE_KEY', ''),
        'secret' => env('TURNSTILE_SECRET_KEY', ''),
    ],

    'b2b' => [
        'notification_email' => env('B2B_NOTIFICATION_EMAIL', 'order@kotlov.by'),
    ],

    'sms_by' => [
        // Set an explicit ISO-8601 activation time only after approval; empty keeps Deal.by SMS off.
        'deal_by_events_from' => env('DEAL_BY_STATUS_SMS_EVENTS_FROM'),
        'enabled' => (bool) env('SMS_BY_ENABLED', false),
        'base_url' => env('SMS_BY_BASE_URL', 'https://app.sms.by'),
        'token' => env('SMS_BY_TOKEN', ''),
        'password_object_id' => env('SMS_BY_PASSWORD_OBJECT_ID', ''),
        'alphaname_id' => env('SMS_BY_ALPHANAME_ID', ''),
        // Mailings: Viber name id (empty = found by sender_name), secret in the webhook URL for «СТОП» replies and statuses.
        'vibername_id' => env('SMS_BY_VIBERNAME_ID', ''),
        'sender_name' => env('SMS_BY_SENDER_NAME', 'KOTLOV.BY'),
        'webhook_secret' => env('SMS_BY_WEBHOOK_SECRET', ''),
        'message' => env('SMS_BY_VERIFICATION_MESSAGE', SmsByClient::CODE_MESSAGE),
        'timeout' => (int) env('SMS_BY_TIMEOUT', 10),
        'verification_ttl' => (int) env('SMS_BY_VERIFICATION_TTL', 300),
    ],

    'procurement' => [
        'email' => env('PROCUREMENT_EMAIL', ''),
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'bot_username' => env('TELEGRAM_BOT_USERNAME'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'allow_in_tests' => (bool) env('TELEGRAM_ALLOW_IN_TESTS', false),
        'orders_chat_id' => env('TELEGRAM_ORDERS_CHAT_ID'),
        'contact_requests_chat_id' => env('TELEGRAM_CONTACT_REQUESTS_CHAT_ID', env('TELEGRAM_ORDERS_CHAT_ID')),
        'registrations_chat_id' => env('TELEGRAM_REGISTRATIONS_CHAT_ID', env('TELEGRAM_CONTACT_REQUESTS_CHAT_ID', env('TELEGRAM_ORDERS_CHAT_ID'))),
        'support_chat_id' => env('TELEGRAM_SUPPORT_CHAT_ID', env('TELEGRAM_CONTACT_REQUESTS_CHAT_ID', env('TELEGRAM_ORDERS_CHAT_ID'))),
        'telephony_chat_id' => env('TELEGRAM_TELEPHONY_CHAT_ID', env('TELEGRAM_ORDERS_CHAT_ID')),
        'mail_chat_id' => env('TELEGRAM_MAIL_CHAT_ID', env('TELEGRAM_ORDERS_CHAT_ID')),
        'installer_applications_chat_id' => env('TELEGRAM_INSTALLER_APPLICATIONS_CHAT_ID', env('TELEGRAM_ORDERS_CHAT_ID')),
        'leads_bot_token' => env('TELEGRAM_LEADS_BOT_TOKEN', ''),
        'leads_webhook_secret' => env('TELEGRAM_LEADS_WEBHOOK_SECRET', ''),
    ],

    // Google search API (serper.dev): КП product pages, Rusklimat photos/specs, Bania enrichment.
    // Read through config(): with a cached config env() returns null in app code.
    'serper' => [
        'key' => env('SERPER_API_KEY'),
    ],

    // Image search fallbacks of catalog:enrich-images (Rusklimat photos).
    'google_cse' => [
        'key' => env('GOOGLE_CSE_KEY'),
        'cx' => env('GOOGLE_CSE_CX'),
    ],

    'bing_image' => [
        'key' => env('BING_IMAGE_KEY'),
    ],

    'ai' => [
        'anthropic_key' => env('ANTHROPIC_API_KEY', ''),
        'api_key' => env('AI_API_KEY', ''),
        'api_url' => env('AI_API_URL', ''),
        'model' => env('AI_MODEL', 'deepseek-chat'),
        'support_chat_timeout' => (int) env('AI_SUPPORT_CHAT_TIMEOUT', 12),
        'match_model' => env('AI_MATCH_MODEL', ''),
        'openai_key' => env('OPENAI_API_KEY', ''),
        'openai_url' => env('OPENAI_API_URL', 'https://api.openai.com/v1/chat/completions'),
        'openai_model' => env('OPENAI_MODEL', 'gpt-4.1'),
        'openai_responses_url' => env('OPENAI_RESPONSES_URL', 'https://api.openai.com/v1/responses'),
        'pdftotext_binary' => env('PDFTOTEXT_BINARY', 'pdftotext'),
        'pdftoppm_binary' => env('PDFTOPPM_BINARY', 'pdftoppm'),
        'deepseek_document_model' => env('DEEPSEEK_DOCUMENT_MODEL', 'deepseek-flash'),
        'proxy' => env('AI_PROXY', ''),
        'research_timeout' => (int) env('AI_RESEARCH_TIMEOUT', 180),
        // Production in Belarus is intentionally pinned to DeepSeek. Do not make
        // the provider selectable through .env: a stale OpenAI setting must not
        // redirect catalogue, OCR or market-research traffic.
        'market_research_provider' => 'deepseek',
        'deepseek_anthropic_url' => env('DEEPSEEK_ANTHROPIC_URL', 'https://api.deepseek.com/anthropic/v1/messages'),
        'deepseek_research_model' => env('DEEPSEEK_RESEARCH_MODEL', 'deepseek-v4-pro'),
        'deepseek_research_fallback_model' => env('DEEPSEEK_RESEARCH_FALLBACK_MODEL', 'deepseek-flash'),
        'market_research_safe_mode' => (bool) env('MARKET_RESEARCH_SAFE_MODE', true),
        'market_research_max_search_uses' => (int) env('MARKET_RESEARCH_MAX_SEARCH_USES', 6),
        'market_research_max_output_tokens' => (int) env('MARKET_RESEARCH_MAX_OUTPUT_TOKENS', 8000),
        'market_research_cache_minutes' => (int) env('MARKET_RESEARCH_CACHE_MINUTES', 360),
        // Background AI web searches a day (photo search, market prices); the manager's own searches are not counted.
        'market_research_daily_background_limit' => (int) env('MARKET_RESEARCH_DAILY_BACKGROUND_LIMIT', 350),
    ],

    'belarus_company_registry' => [
        'url' => env('BELARUS_COMPANY_REGISTRY_URL', 'https://api.contragento.by/api/check'),
        'username' => env('BELARUS_COMPANY_REGISTRY_USERNAME', ''),
        'password' => env('BELARUS_COMPANY_REGISTRY_PASSWORD', ''),
    ],

    'deal_by' => [
        'base_url' => env('DEAL_BY_API_BASE_URL', 'https://my.deal.by/api/v1'),
        'token' => env('DEAL_BY_API_TOKEN', ''),
        'connect_timeout' => (int) env('DEAL_BY_API_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('DEAL_BY_API_TIMEOUT', 20),
        'orders_capture_enabled' => (bool) env('DEAL_BY_ORDERS_CAPTURE_ENABLED', false),
        'orders_initial_lookback_days' => (int) env('DEAL_BY_ORDERS_INITIAL_LOOKBACK_DAYS', 30),
        'orders_overlap_minutes' => (int) env('DEAL_BY_ORDERS_OVERLAP_MINUTES', 15),
        // Deal.by misses orders in a short «modified since» window: every run asks again for the last days.
        'orders_recheck_days' => (int) env('DEAL_BY_ORDERS_RECHECK_DAYS', 3),
    ],

    'ozon' => [
        'base_url' => env('OZON_API_BASE_URL', 'https://api-seller.ozon.ru'),
        'client_id' => env('OZON_CLIENT_ID', ''),
        'api_key' => env('OZON_API_KEY', ''),
        'connect_timeout' => (int) env('OZON_API_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('OZON_API_TIMEOUT', 30),
        // The FBS warehouse of the cabinet: «Минск, Селицкого 23/10».
        'warehouse_id' => env('OZON_WAREHOUSE_ID', '1020005041842960'),
        // Switched on the server by the Server Artisan tasks ozon-stock-on / ozon-stock-off.
        'stock_sync_enabled' => (bool) env('OZON_STOCK_SYNC_ENABLED', false),
        // 1C is read from 9 to 18; its last evening read serves the night. Older stock is not trusted: Ozon gets 0.
        'stock_max_age_hours' => (int) env('OZON_STOCK_MAX_AGE_HOURS', 18),
    ],

    'webpay' => [
        'enabled' => (bool) env('WEBPAY_ENABLED', false),
        'test_mode' => (bool) env('WEBPAY_TEST_MODE', true),
        'store_id' => env('WEBPAY_STORE_ID', ''),
        'store_name' => env('WEBPAY_STORE_NAME', 'KOTLOV.BY'),
        'secret_key' => env('WEBPAY_SECRET_KEY', ''),
        'username' => env('WEBPAY_USERNAME', ''),
        'password' => env('WEBPAY_PASSWORD', ''),
        'payment_url' => env('WEBPAY_PAYMENT_URL', 'https://securesandbox.webpay.by/'),
        'api_url' => env('WEBPAY_API_URL', 'https://sandbox.webpay.by'),
        'currency' => env('WEBPAY_CURRENCY', 'BYN'),
        'timeout' => (int) env('WEBPAY_TIMEOUT', 15),
        'sandbox_emails' => env('WEBPAY_SANDBOX_EMAILS', 'test@kotlov.by'),
    ],

    'libreoffice' => [
        'binary' => env('LIBREOFFICE_BIN'),
    ],

];
