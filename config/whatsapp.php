<?php

declare(strict_types=1);

/*
| WhatsApp channel of the assistant (Meta Cloud API). Plan: analisis_requerimientos/
| analisis_implementacion_agente/plan_canal_whatsapp/. Secrets come from .env and are never logged.
*/

return [
    // false: the webhook acknowledges and drops every event, so the channel is off without touching Meta.
    'enabled' => (bool) env('WHATSAPP_ENABLED', false),

    'graph_url' => env('WHATSAPP_GRAPH_URL', 'https://graph.facebook.com'),
    'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v25.0'),
    'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
    'business_account_id' => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
    'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
    'app_secret' => env('WHATSAPP_APP_SECRET'),
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
    'timeout' => (int) env('WHATSAPP_TIMEOUT', 15),

    // Entrega A: the only enabled number is the administrator's (plan v2, D2).
    'admin' => [
        'wa_id' => env('WHATSAPP_ADMIN_WA_ID'),
        // Where replies go. Argentine numbers arrive as 549… but Meta's allow-list may expect 54 + area + 15 + number.
        'send_to' => env('WHATSAPP_ADMIN_SEND_TO'),
        'tenant' => env('WHATSAPP_ADMIN_TENANT'),
        'user_email' => env('WHATSAPP_ADMIN_USER_EMAIL'),
    ],

    // Origin of the tenant's SPA, for the links of emit_action.
    // Message templates approved in Meta, needed to write first outside the 24 h window.
    'templates' => [
        'language' => env('WHATSAPP_TEMPLATE_LANGUAGE', 'es_AR'),
        // Body: «{{1}}: ¿siguen juntos en {{2}} {{3}} y los toros {{4}}?» · quick replies «Sí», «Hubo cambios».
        'service_location_reminder' => env('WHATSAPP_TEMPLATE_SERVICE_REMINDER', 'service_location_reminder'),
    ],

    'app_base_url' => env('WHATSAPP_APP_BASE_URL', 'http://localhost:3000'),

    'conversation' => [
        'idle_hours' => (int) env('WHATSAPP_CONVERSATION_IDLE_HOURS', 6),
        'pending_minutes' => 30,
        'history_messages' => 20,
    ],

    'tokens' => [
        'turn_minutes' => 15,
        'connection_days' => 180,
    ],
];
