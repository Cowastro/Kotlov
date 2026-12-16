# Product.sku — проверка 16.12.2026

## Причина и реальный пример

[Отчёт GSC](https://search.google.com/search-console/r/merchant-listings/drilldown?resource_id=sc-domain%3Akotlov.by&item_key=CgcIDhoDc2t1EAIYLg): один элемент с предупреждением «Недопустимая длина строки в поле sku»; последнее сканирование 15.12.2026, первое обнаружение 16.12.2026. Сохранённый HTML в панели GSC сообщает `Supported string length: [1, 50]` (в польском интерфейсе: `Obsługiwana długość ciągu znaków: [1, 50]`). Проверку исправления в GSC не запускали.

[Дверь Fireway 2000×800 графит матовый](https://kotlov.by/dveri-dlya-ban-i-saun/dver-dlia-bani-stekliannaia-fireway-2000800-grafit-matovyi).

| Источник | Тип | Значение Product.sku | Длина |
| --- | --- | --- | --- |
| Сканирование GSC 15.12.2026 | JSON string | `FIREWAY-DVER-STEKLIANNAIA-FIREWAY-2X08-GRAFIT-MATOVYI` | 53 |
| Текущий публичный HTML 16.12.2026 | JSON string | то же значение | 53 |
| Исправленный пример | поле отсутствует | без обрезания и подстановки ID | — |

На странице проверены все JSON-LD script: один Product; дополнительных Product в microdata/RDFa нет. Серверный HTML и браузерный DOM согласуются. Причина — прямой вывод SKU любой длины; дополнительно прежняя ветка при null подставляет числовой database ID. Это поведение JSON-LD исправляется без изменения артикулов.

## Проверка правила длины

[Google Search Central](https://developers.google.com/search/docs/appearance/structured-data/merchant-listing#product) требует Text, пригодный для Unicode interchange, без Unicode whitespace; рекомендует ASCII. Эта документация не указывает предел 50. [Документация ID Merchant Center](https://support.google.com/merchants/answer/6324405) отдельно задаёт 1–50 для ID; её недостаточно как единственного доказательства правила JSON-LD.

Поэтому проверен [воспроизводимый Rich Results Test](https://search.google.com/test/rich-results/result/r%2Fmerchant-listings?id=xL-VXOe7gwXX5qgln8WPfw) по [fixture](fixtures/sku-length-boundary.html):

- 50 `A`: нет предупреждения sku.
- 51 `A`: предупреждение `Invalid string length in field sku`.
- sku отсутствует: нет предупреждения sku.
- Четыре прочих предупреждения минимального примера одинаковы у 50 и отсутствующего sku; у 51 их пять.

Лимит в код добавлен после этой проверки. Пробелы Unicode, управляющие/служебные и непригодные для обмена символы не удаляются, а приводят к пропуску всего необязательного поля. Валидная строка сохраняется дословно, включая ведущие нули.

## До/после и Rich Results Test

[До](fixtures/fireway-sku-before.html) и [после](fixtures/fireway-sku-after.html) содержат только публичную разметку примера, без сессии, CSRF, менеджерских данных или клиентских реквизитов. Удалено только свойство sku. Это тест кода, не исправление рабочего URL.

[Результат исправленного примера](https://search.google.com/test/rich-results/result/r%2Fmerchant-listings?id=_vRgSaJmxw1uvE7v1R_vrA): один валидный Merchant listing, без предупреждений. Использованы публичный Product JSON-LD и canonical; тело страницы минимально. В RRT переданы тот же mpn и все прежние поля offers.

Неизменны: `price="544.00"`, `priceCurrency="BYN"`, `availability="https://schema.org/LimitedAvailability"`, canonical/offer URL, доставка, возвраты и mpn. Шаблон карточки, фиды, синхронизация, цены, остатки и БД не меняются.

## Автоматические проверки и следующий шаг

`ProductSchemaSkuTest` проверяет JSON-LD именно в HTML штатной карточки: обычный SKU, ведущие нули, `0`, 50/51 символ, 50 Unicode-символов, реальный формат Fireway 53, null, пустую строку, обычный/неразрывный/узкий неразрывный пробелы, табуляцию, перевод строки, U+0085, U+200D и управляющий символ. Проверяются все Product-узлы, сохранение исходного sku в БД, полное равенство остальной Product-разметки (кроме независимого прежнего поведения mpn), offers и canonical.

PHP 8.3 и 8.4: 20 тестов / 230 проверок, зелёные локально. Полный CI запускается PR.

После отдельно разрешённых merge/deploy: проверить рабочий HTML того же URL и запустить «Проверить исправление» в указанном отчёте GSC. В этой задаче merge/deploy и запуск GSC validation не выполнялись.
