<?php

return [
    'enabled' => (bool) env('ORDER_ASSISTANT_ENABLED', false),
    'start_at' => env('ORDER_ASSISTANT_START_AT'),
    'after_order_id' => (int) env('ORDER_ASSISTANT_AFTER_ORDER_ID', 0),
    'stock_max_age_hours' => 24,
];
