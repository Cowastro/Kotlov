# supplier:price-diff — полный diff версии прайса (задача 4, шаг 1)

Read-only сравнение одной версии прайса из staging с текущими предложениями поставщика. Это первый шаг задачи 4 из [roadmap.md](roadmap.md). Отдельное подтверждённое применение версии со снимком, проверкой конкурирующих правок и откатом будет следующим PR. До этого diff **ничего не разрешает**: лучший возможный исход — `review_required`.

## Запуск

```sh
php artisan supplier:price-diff berezka --format=json
php artisan supplier:price-diff berezka --import-id=42 --previous-id=40 --jump-percent=30 --limit=200
```

- **Версия**: запись `supplier_price_imports` и её строки `supplier_price_items` (их кладёт `supplier:import`). По умолчанию берётся последняя версия поставщика.
- **База**: все `supplier_products` поставщика (по точному `supplier_article` после trim), предыдущая не failed версия и розничные `products.price` сматченных товаров.
- **Параметры**: `--jump-percent` (по умолчанию 50) — порог скачка цены. `--partial-percent` (по умолчанию 50) — версия меньше этой доли базы считается частичной. `--limit` — строк на категорию в выводе, 1–1000; счётчики всегда полные.
- **Коды возврата**: 0 — diff построен (даже если он заблокирован), 2 — неверные параметры или поставщик/версия не найдены, 1 — diff не построен. Текст исключения БД не печатается.

## Категории строк

| Категория | Значение |
|---|---|
| `new` | Артикула нет среди текущих предложений |
| `price_changed` / `price_jump` | Цена изменилась; скачок — от порога или без прежней цены. Сравнение только в одной валюте |
| `stock_changed` / `unchanged` | Изменилось наличие / ничего не изменилось |
| `absent_in_file` | Предложение есть, в версии строки нет. **Это не нулевой остаток** |
| `currency_mismatch` | Валюта версии отличается от валюты предложения — не сравнивается |
| `non_positive_price` | Цена ≤ 0 |
| `duplicate_article` | Артикул повторяется; `conflicting_values` — разные цена или наличие |
| `unmatched` / `name_only_match` | Строка не сопоставлена / сопоставлена только по названию (сходство названия не разрешает связь) |
| `link_conflict` | Строка указывает на другой товар, чем текущая связь предложения |
| `retail_would_change` | Старый `prices:update` записал бы закупочную цену в розничную `products.price` |

## Флаги и блокировка

Блокируют применение: `import_failed`, `import_not_ready`, `empty_version`, `staging_incomplete` (строк меньше или больше заявленного), `partial_file`, `mixed_currency`, `concurrent_imports` (другая pending/processing версия того же поставщика), `baseline_changed_after_staging` (предложения изменены после создания версии), `non_positive_prices`, `link_conflicts`, `currency_mismatch`, `duplicate_article_conflicts`.

Требуют внимания, но не блокируют: `same_content_as_previous` (тот же `content_sha256`, что у предыдущей версии), `mixed_rate`, `retail_overwrite_risk`, `unmatched_rows`, `name_only_matches`, `price_jumps`, `duplicate_articles`.

`content_sha256` считается по нормализованным строкам staging: артикул, цена, валюта, курс, наличие, количество. Это не хеш байтов файла: `supplier:import` его не сохраняет. Единица измерения, НДС и кратность упаковки в staging тоже не записываются. Они перечислены в `not_recorded_in_staging` и требуют ручной сверки.

## Границы

Только SELECT. Нет изменения staging, сопоставления, применения цен, создания товаров, сети, писем, уведомлений и очередей. Отчёт относится к текущему состоянию БД на момент запуска. Синхронизации поставщиков, которые пишут напрямую в `supplier_products` (sync-* команды), этим diff не покрываются: у них нет версии в staging.

```sh
php artisan test --compact tests/Feature/SupplierPriceDiffTest.php
```

Отключение: не запускать команду. Откат PR удаляет команду и документ, откат БД не нужен.
