<?php

return [
    // Rollout is explicitly off. Preview commands work without enabling incoming processing.
    'enabled' => (bool) env('CRM_MAIL_INTENT_ENABLED', false),
    'automatic_price_updates' => (bool) env('CRM_MAIL_PRICE_UPDATES_ENABLED', false),
    'price_alerts_enabled' => (bool) env('CRM_MAIL_PRICE_ALERTS_ENABLED', false),
    // Чистый берег: the assistant hands the daily stock XLS to the standard import. Off by default; needs `enabled` too.
    'bereg_stock_import' => (bool) env('CRM_MAIL_BEREG_STOCK_IMPORT', false),
    // Exact mailboxes (CRM mailbox e-mail) the daily file is accepted from; empty = none.
    'bereg_stock_mailboxes' => array_values(array_filter(array_map('trim', explode(',', (string) env('CRM_MAIL_BEREG_STOCK_MAILBOXES', ''))))),
    'history_limit' => 20,
];
