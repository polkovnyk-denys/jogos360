<?php

return [
    'bot_token' => env('BOT_TOKEN', ''),
    'admins' => env('ADMIN_IDS', ''),
    'support' => env('SUPPORT', ''),
    'terms_url' => env('TERMS_URL', ''),
    'timezone' => env('TIMEZONE', 'UTC'),
    'webhook_url' => env('WEBHOOK_URL'),
    'webhook_secret' => env('WEBHOOK_SECRET', ''),
    'checkout_url' => env('CHECKOUT_URL'),
    'project_key' => env('PROJECT_KEY', ''),
    'service_bot_token' => env('SERVICE_BOT_TOKEN', ''),
    'service_chat_id' => env('SERVICE_CHAT_ID', ''),
    'api_token' => env('API_TOKEN', ''),
    'tochka_client_id' => env('TOCHKA_CLIENT_ID', ''),
    'tochka_client_secret' => env('TOCHKA_CLIENT_SECRET', ''),
    'currency_api_key' => env('CURRENCY_API_KEY', ''),
    'stars_usd_sell_rate_x1000' => env('STARS_USD_SELL_RATE_X1000', 1300),
    'ai_support_url' => env('AI_SUPPORT_URL', ''),
    'ai_support_api_key' => env('AI_SUPPORT_API_KEY', ''),
];
