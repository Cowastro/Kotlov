<?php

return [
    'catalog_counts_cache_seconds' => (int) env('SHOP_CATALOG_COUNTS_CACHE_SECONDS', 300),

    // Отдельный контакт оптового отдела. Он показывается только внутри
    // закрытого B2B-кабинета и не используется на розничной витрине.
    'b2b_contact' => [
        'phone' => '+375 (29) 354-40-41',
        'phone_href' => '+375293544041',
        'email' => 'b2b@kotlov.by',
    ],

    'chimney_bundle_discount' => [
        'enabled' => true,
        'percent' => 10,
        'self_selection_percent' => 5,
        'preferred_brand_slug' => 'teplov-i-suhov',
        'chimney_category_slugs' => [
            'dymohody', 'dymoxody-dlya-pechej', 'dymoxody-dlya-bani',
            'dymoxody-dlya-kaminov', 'prochie-dymohod', 'dymohody-nerzhaveyushchie',
            'koaxial-dymoxod', 'shibery-dymohod', 'kondensatootvody',
            'krepleniya-dymohod', 'zonty-deflektory', 'teplosyomniki',
            'perehody-adaptery-dymohod', 'zaglushki-dymohod', 'truby-mono',
            'troyniki-mono', 'kolena-mono', 'truby-sendvich',
            'troyniki-sendvich', 'kolena-sendvich',
        ],
        'equipment_category_slugs' => [
            'kotly', 'kotly-otopleniya', 'gazovye', 'tverdotoplivnye',
            'kaminy', 'topki', 'pechki', 'pechi',
            'pechi-kaminy', 'burzhuiki-pechi', 'dlya-dachi',
            'peci-drovianye-otopitelnye', 'drovyanye-pechi-dlya-bani',
            'drovianye-peci-bannye',
        ],
        'excluded_equipment_category_slugs' => [
            'elektricheskie', 'elektrokamenki', 'elektrokamini',
            'bio-kaminy', 'biokaminy', 'teplovyie-nasosyi', 'teplovye-nasosy',
        ],
    ],

    // Публичная выгода за самостоятельное оформление через корзину.
    'online_order_discount' => [
        // Dumping mode default. Off: the −3% is not advertised (no banner, no online prices) and not applied by
        // itself; ONLINE3 typed by hand still works. The admin switch on «Промокоды» overrides it (CartCouponService::onlineDiscountIsPublic).
        'public' => (bool) env('SHOP_ONLINE_DISCOUNT_PUBLIC', false),
        'code' => 'ONLINE3',
        'percent' => 3,
        // If a verified manual purchase price is known, do not advertise or apply
        // ONLINE3 when the discounted selling price would fall below this margin.
        'minimum_margin_percent' => 10,
        'excluded_category_slugs' => [
            'teplovyie-nasosyi',
        ],
        'excluded_supplier_codes' => [
            'thermostudio',
            'termostudia',
        ],
        'excluded_payment_methods' => [
            'installment_6',
        ],
    ],

    'after_hours_online' => [
        'enabled' => false,
        'city_slug' => 'minsk',
        'operator_unp' => '193265863',
        'timezone' => 'Europe/Minsk',
        'working_hours' => [
            1 => ['09:00', '18:00'],
            2 => ['09:00', '18:00'],
            3 => ['09:00', '18:00'],
            4 => ['09:00', '18:00'],
            5 => ['09:00', '17:00'],
        ],
        // Dates are evaluated in Europe/Minsk. Add public holidays as comma-separated
        // YYYY-MM-DD values in SHOP_CLOSED_DATES. A dated override wins over both the
        // weekly schedule and the closed-date list (useful for shortened working days).
        'closed_dates' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('SHOP_CLOSED_DATES', ''))
        ))),
        'working_hours_overrides' => [],
        'schedule_label' => 'Пн–Чт 9:00–18:00, Пт 9:00–17:00 (Минск)',
    ],

    // Операционные пороги для очереди менеджера.
    'order_management' => [
        'minimum_margin_percent' => 10,
    ],

    // Фиксированные B2B-скидки от актуальной розничной цены товара.
    // Предложение поставщика по-прежнему определяет доступность и остаток,
    // но цена для партнёра рассчитывается от витринной розницы.
    // Это дилерская цена для всех партнёров (СБГ бай и остальные): скидка уровня партнёра сверху не добавляется.
    'b2b_brand_retail_discounts' => [
        'belomo' => 12,
        'беломо' => 12,
        'ecokamin' => 20,
        'экокамин' => 20,
        'tsar-pechi' => 20,
        'царьпечи' => 20,
    ],

    // Опт B2B из загруженного прайса поставщика (с НДС) вместо цены 1С; остатки остаются из 1С.
    // Теплов и Сухов — пока в 1С не обновят оптовые цены по прайсу 03.11.2026.
    'b2b_price_list_wholesale_suppliers' => ['teplov'],

    // Цена B2B от розницы для отдельных веток конкретного поставщика.
    'b2b_supplier_category_retail_discounts' => [
        'sanbusinessgroup' => [
            'teplovyie-nasosyi' => 15,
            'teplovye-nasosy-vozduh-voda' => 15,
            'geotermalnye-teplovye-nasosy' => 15,
            'teplovye-nasosy-dlya-basseynov' => 15,
        ],
    ],

    // Автоматическая передача заявок поставщику всегда выключена по умолчанию.
    // Администратор может включить её отдельно только после успешной ручной выборки.
    'supplier_auto_transfer' => [
        'minimum_successful_requests' => 3,
        'minimum_control_days' => 7,
        'sample_size' => 5,
        'batch_size' => 100,
    ],

    // Пороги read-only рыночных сигналов. Они никогда не меняют цену автоматически.
    'market_intelligence' => [
        'suspicious_low_percent' => 5,
    ],

    // ─────────────────────────────────────────────────────────────────
    // Способы доставки
    // price: стоимость в BYN (0 = бесплатно, null = рассчитывается отдельно)
    // free_from: порог бесплатной доставки (null = никогда не бесплатна)
    // ─────────────────────────────────────────────────────────────────
    'delivery_methods' => [
        'evropochta' => [
            'name' => 'Европочта до отделения',
            'price' => null,
            'free_from' => null,
        ],
        'pickup' => [
            'name' => 'Самовывоз',
            // In the checkout: a fallback, the date is agreed with the manager.
            'checkout_name' => 'Самовывоз со склада — дату согласует менеджер',
            'price' => 0,
            'free_from' => null,
            'address' => 'г. Минск, ул. Селицкого, д. 23/10',
            'work_time' => 'по предварительному согласованию с консультантом',
        ],
        'courier' => [
            'name' => 'Нашим транспортом в пределах МКАД-2',
            'price' => 10,
            'free_from' => 400,
        ],
        'own_transport' => [
            'name' => 'Нашим транспортом в города по графику',
            'price' => 30,
            'free_from' => 1000,
            'price_tiers' => [
                ['from' => 1000, 'price' => 0],
                ['from' => 500, 'price' => 20],
                ['from' => 0, 'price' => 30],
            ],
            'routes' => [
                [
                    'days' => 'Понедельник, среда и пятница',
                    'destinations' => ['Минск и населённые пункты в пределах МКАД-2'],
                ],
                [
                    'days' => 'Вторник',
                    'destinations' => [
                        'Молодечно', 'Сморгонь', 'Островец', 'Ошмяны', 'Вороново',
                        'Лида', 'Новогрудок', 'Столбцы',
                    ],
                ],
                [
                    'days' => 'Четверг',
                    'destinations' => [
                        'Бегомль', 'Докшицы', 'Глубокое', 'Полоцк', 'Новополоцк',
                        'Ушачи', 'Лепель', 'Чашники', 'Новолукомль', 'Сенно', 'Крупки',
                        'Борисов', 'Березино', 'Червень', 'Жодино', 'Смолевичи',
                    ],
                ],
                [
                    'days' => 'Пятница',
                    'destinations' => [
                        'Волковыск', 'Зельва', 'Слоним', 'Барановичи', 'Несвиж',
                        'Столбцы', 'Дзержинск', 'Узда',
                    ],
                ],
            ],
            'schedule_note' => 'Точную дату и время доставки менеджер подтвердит после оформления заказа. При отклонении от маршрута стоимость рассчитывается индивидуально.',
        ],
        'transport' => [
            'name' => 'Транспортная компания по Беларуси',
            'price' => 60,
            'free_from' => 1000,
        ],
        'b2b_delivery' => [
            'name' => 'Доставка по согласованию',
            'checkout_name' => 'Доставка — стоимость и срок подтвердит менеджер',
            'price' => null,
            'free_from' => null,
        ],
    ],

    // ─────────────────────────────────────────────────────────────────
    // Общий порог бесплатной доставки (используется в прогресс-баре)
    // ─────────────────────────────────────────────────────────────────
    'free_delivery_threshold' => 400,

    // ─────────────────────────────────────────────────────────────────
    // Особые правила: категории, для которых бесплатная доставка НЕ действует
    // ─────────────────────────────────────────────────────────────────
    'no_free_delivery_slugs' => [
        'kamni-dlya-bani',
        'kamni',
    ],

    // ─────────────────────────────────────────────────────────────────
    // Способы оплаты
    // name — короткое название (используется в админке и странице заказа)
    // desc — подробности (показываются в форме checkout под названием)
    // ─────────────────────────────────────────────────────────────────
    'payment_methods' => [
        'evropochta_cod' => [
            'name' => 'Оплата при получении в Европочте',
            'desc' => 'Оплатите заказ и доставку в отделении. Комиссию за наложенный платёж оплачивает магазин.',
        ],
        'cash' => [
            'name' => 'Наличными',
            'desc' => 'При получении товара',
        ],
        'card' => [
            'name' => 'Банковской платежной карточкой',
            'desc' => 'MasterCard, Visa, Visa Electron, Maestro, Белкарт',
        ],
        'bank_transfer' => [
            'name' => 'Безналичный расчёт',
            'desc' => '100% предоплата на расчётный счёт интернет-магазина',
        ],
        'currency_transfer' => [
            'name' => 'Оплата для РФ и Казахстана',
            'desc' => 'Оплата в российских рублях и/или евро на валютный счёт',
        ],
        'installment_6' => [
            'name' => 'Рассрочка на 6 месяцев',
            'desc' => 'Оставьте заявку — менеджер подтвердит доступность рассрочки и поможет с оформлением',
            'requires_manager_follow_up' => true,
            'video_url' => 'https://www.youtube.com/watch?v=nw2v3z5BZms',
        ],
        'credit_3_years' => [
            'name' => 'Кредит до 3 лет',
            'desc' => 'Подробности уточняйте у менеджеров',
        ],
        'online_card' => [
            'name' => 'Онлайн-оплата картой',
        ],
        'halva' => [
            'name' => 'Карта «Халва»',
            'desc' => 'Рассрочка до 2 месяцев без первого взноса',
            'terminal' => '87015502',
        ],
        'belgazprombank' => [
            'name' => 'Белгазпромбанк',
            'desc' => 'Рассрочка на 3 месяца',
        ],
        'belarusbank_magnit' => [
            'name' => 'Беларусбанк «Магнит Green»',
            'desc' => 'Рассрочка на 2 месяца',
        ],
        'cherepaha' => [
            'name' => 'Карта «Черепаха» от ВТБ',
            'desc' => 'Рассрочка до 8 месяцев',
        ],
        'webpay' => [
            'name' => 'WEBPAY',
            'desc' => 'VISA, MasterCard, БЕЛКАРТ',
        ],
        'erip' => [
            'name' => 'Система «Расчёт» (ЕРИП)',
            'desc' => 'Оплата по номеру заказа через интернет-банкинг, мобильный банкинг, инфокиоск, банкомат или кассу банка',
        ],
        'invoice' => [
            'name' => 'По счёту (для организаций)',
            'desc' => 'Реквизиты по УНП; счёт после проверки наличия менеджером',
        ],
        'invoice_deferred' => [
            'name' => 'По счёту с отсрочкой',
            'desc' => 'Только в пределах согласованного кредитного лимита B2B-клиента',
        ],
    ],

    // Номер терминала для карт рассрочки
    'terminal_number' => '87015502',

    // Способы оплаты доступные в форме checkout (подмножество payment_methods)
    // Временно, до подписания договора эквайринга, на сайте оставлены
    // только наличные и заявка на рассрочку. После подписания договора достаточно
    // задать LIMITED_PAYMENT_MODE=false и очистить config cache.
    'limited_payment_mode' => (bool) env('LIMITED_PAYMENT_MODE', true),
    'checkout_payment_methods' => env('LIMITED_PAYMENT_MODE', true)
        ? ['cash', 'installment_6']
        : ['cash', 'card', 'bank_transfer', 'installment_6', 'invoice'],

    // Партнёрская цена не совмещается с розничной рассрочкой. Оплата по счёту
    // доступна B2B-клиенту независимо от временного ограничения эквайринга.
    'b2b_checkout_payment_methods' => ['invoice_deferred', 'invoice'],

    'b2b_checkout_delivery_methods' => ['b2b_delivery', 'pickup'],

    // Типы доставки доступные в форме checkout
    // Delivery first; pickup from the warehouse last, never preselected.
    'checkout_delivery_methods' => [
        'courier',
        'own_transport',
        'transport',
        'pickup',
    ],
];
