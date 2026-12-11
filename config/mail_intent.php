<?php

return [
    // Rollout is explicitly off. Preview commands work without enabling incoming processing.
    'enabled' => (bool) env('CRM_MAIL_INTENT_ENABLED', false),
    'automatic_price_updates' => (bool) env('CRM_MAIL_PRICE_UPDATES_ENABLED', false),
    'price_alerts_enabled' => (bool) env('CRM_MAIL_PRICE_ALERTS_ENABLED', false),
    // Чистый берег: the mail ingest hands the daily stock XLS to the standard import on «supplier-mail».
    // Off by default; its own switch, independent of `enabled` and of the assistant's global pause.
    // A new variable name, so that an old CRM_MAIL_BEREG_STOCK_IMPORT=true does not switch it on by itself.
    'bereg_stock_import' => (bool) env('CRM_BEREG_MAIL_IMPORT', false),
    // Exact mailboxes (CRM mailbox e-mail) the daily file is accepted from; empty = none.
    'bereg_stock_mailboxes' => array_values(array_filter(array_map('trim', explode(',', (string) env('CRM_MAIL_BEREG_STOCK_MAILBOXES', ''))))),
    'ecokamin_stock_import' => (bool) env('CRM_ECOKAMIN_MAIL_STOCK_IMPORT', false),
    'ecokamin_stock_mailboxes' => array_values(array_filter(array_map('trim', explode(',', (string) env('CRM_ECOKAMIN_MAIL_STOCK_MAILBOXES', ''))))),
    'ecokamin_stock_senders' => ['chernyshov@ecokamin.ru'],
    'history_limit' => 20,
];
