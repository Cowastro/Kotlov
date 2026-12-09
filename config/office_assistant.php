<?php

return [
    // Local acceptance only; production and the general queue cannot enter this path.
    'intake_review' => (bool) env('OFFICE_ASSISTANT_INTAKE_REVIEW', false),
    'enabled' => (bool) env('OFFICE_ASSISTANT_ENABLED', false),
    'start_at' => env('OFFICE_ASSISTANT_START_AT'),
    'mailbox_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('OFFICE_ASSISTANT_MAILBOX_IDS', ''))))),
    // One explicitly verified account ID, never a name match or all inactive employees.
    'former_manager_id' => env('OFFICE_ASSISTANT_FORMER_MANAGER_ID'),
    'supplier_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('OFFICE_ASSISTANT_SUPPLIER_IDS', ''))))),
    'telegram_enabled' => (bool) env('OFFICE_ASSISTANT_TELEGRAM_ENABLED', false),
    'telegram_chat_id' => env('OFFICE_ASSISTANT_TELEGRAM_CHAT_ID'),
    'stock_max_age_hours' => 3,
];
