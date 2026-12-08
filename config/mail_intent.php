<?php

return [
    // Rollout is explicitly off. Preview commands work without enabling incoming processing.
    'enabled' => (bool) env('CRM_MAIL_INTENT_ENABLED', false),
    'automatic_price_updates' => (bool) env('CRM_MAIL_PRICE_UPDATES_ENABLED', false),
    'price_alerts_enabled' => (bool) env('CRM_MAIL_PRICE_ALERTS_ENABLED', false),
    'history_limit' => 20,
];
