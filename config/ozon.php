<?php

/*
 * Ozon fees for the chimney report, read from the public calculator (calculator.ozon.ru) on 28.12.2026:
 * types «Труба дымоходная» and «Элемент дымохода», scheme FBS, Беларусь → Москва, handed over at a pick-up point.
 * Nothing here talks to Ozon.
 */
return [
    'fees_date' => '28.12.2026',
    // Price limit in RUB => fee share of the price; the last one has no limit.
    'commission' => [
        ['up_to' => 100, 'rate' => 0.17],
        ['up_to' => 300, 'rate' => 0.23],
        ['up_to' => null, 'rate' => 0.51],
    ],
    'acquiring' => 0.01,
    // Volume in litres => handling and delivery of one parcel in RUB; it does not depend on the price.
    'delivery' => [1 => 128, 3 => 135, 5 => 146, 10 => 163, 20 => 202, 40 => 283, 80 => 421, 150 => 675, 190 => 868],
    'chimney_report' => [
        'brand' => 'Теплов и Сухов',
        // The house retail markup over the cost.
        'markup' => 40,
        // Parts of the brand that are not stainless steel.
        'not_steel' => ['силикон', 'теплоизоляц', 'полимер', 'баннер', 'стенд'],
    ],
];
