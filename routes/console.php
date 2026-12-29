<?php

use App\Models\B2bClient;
use App\Models\PartnerProgramLevel;
use App\Models\SupplierSync;
use App\Services\B2bOrders\StaffSelectionReservation;
use App\Services\Integrations\OneCBridge\OneCPostingReminder;
use App\Services\Integrations\OneCBridge\OneCReadWindow;
use App\Services\OfficeAssistant\AssistantOwnership;
use App\Services\Orders\OrderDealControlNotifier;
use App\Services\Orders\OrderStatusSmsNotifier;
use App\Services\Orders\StaleOrderFollowUpReminder;
use App\Services\PartnerLevelEvaluator;
use App\Services\Shipping\VamExpressSettings;
use App\Services\Suppliers\BeregMailStockImport;
use App\Services\Suppliers\EurotermPortalCredentials;
use App\Services\Suppliers\TdKomplektFeed;
use App\Services\Suppliers\TskExportLink;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Schedule::command('finshop:sync-applications')->everyFiveMinutes()->withoutOverlapping(5)->runInBackground();

Schedule::command('shipping:sync-evropochta-status')
    ->everyFiveMinutes()->withoutOverlapping(5)->runInBackground();

Schedule::command('shipping:sync-vamexpress')
    ->everyMinute()
    ->when(fn () => app(VamExpressSettings::class)->due())
    ->withoutOverlapping(10)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/vamexpress-sync.log'));

Schedule::command('supplier:sync-euroterm --apply --scheduled')
    ->everyFiveMinutes()
    ->when(fn () => app(EurotermPortalCredentials::class)->due())
    ->withoutOverlapping(15)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/euroterm-sync.log'));

// tools.by allows at most 10 exports/hour. One full CSV per hour, with a private cache and request spacing.
Schedule::command('supplier:sync-td-komplekt --apply --create-new')
    ->hourlyAt(30)
    ->when(fn () => Storage::disk('local')->exists(TdKomplektFeed::DIRECTORY.'/config.json')
        && SupplierSync::where('key', 'td_komplekt_csv')->where('is_active', true)->exists())
    ->withoutOverlapping(45)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/td-komplekt-sync.log'));

Schedule::command('b2b:process-specification-ocr --limit=2')
    ->everyMinute()
    ->withoutOverlapping(20)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/b2b-specification-ocr.log'));

Schedule::command('integration:scan-issues')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground();

// Deal.by orders first land in an encrypted, idempotent inbox and are then
// projected into the regular manager workflow. Capture stays inert until
// explicitly enabled.
Schedule::command('deal:pull-orders')
    // Offset from the supplier auto-publish task so both do not open a DB
    // connection in the same second on every even minute.
    ->cron('1-59/2 * * * *')
    ->when(fn (): bool => (bool) config('services.deal_by.orders_capture_enabled'))
    ->withoutOverlapping(5)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/deal-by-orders.log'));

Schedule::command('integration:prune-exchange-files')
    ->dailyAt('03:20')
    ->timezone('Europe/Minsk')
    ->withoutOverlapping(30)
    ->appendOutputTo(storage_path('logs/integration-exchange-cleanup.log'));

Schedule::command('telephony:sync-a1')
    ->cron('2-59/5 * * * *')
    ->withoutOverlapping(10)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/a1-telephony-sync.log'));

Schedule::command('crm:mail-sync')
    ->cron('4-59/5 * * * *')
    ->withoutOverlapping(10)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/crm-mail-sync.log'));

// Viber/SMS рассылки CRM: отправляет только запущенные менеджером рассылки и обновляет статусы доставки.
Schedule::command('crm:send-mailings')
    ->everyMinute()
    ->withoutOverlapping(15)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/crm-mailings.log'));

Schedule::command('commercial-documents:expire-quotes')
    ->dailyAt('00:15')
    ->timezone('Europe/Minsk')
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/commercial-documents.log'));

Schedule::command('commercial-documents:notify-control')
    ->dailyAt('09:00')
    ->timezone('Europe/Minsk')
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/commercial-documents.log'));

// Черновики попадают в кабинет только у поставщиков, для которых администратор
// отдельно включил автоматическую передачу после успешного контрольного периода.
// У всех существующих поставщиков настройка по умолчанию выключена.
Schedule::command('orders:auto-publish-supplier-requests --apply')
    ->everyTwoMinutes()
    ->withoutOverlapping(5)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/supplier-order-auto-transfer.log'));

// Рыночные цены: команда сама выбирает только активные, явно разрешённые и
// наступившие по расписанию источники. Без адаптера или разрешения запросов нет.
Schedule::command('market:collect-prices')
    ->cron('8,23,38,53 * * * *')
    ->withoutOverlapping(20)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/market-price-collection.log'));

// Утренняя сводка «Цены конкурентов» (hot.by, teplodvor.by): только уведомление, цены не меняются.
Schedule::command('market:competitor-digest')
    ->weekdays()
    ->at('08:40')
    ->timezone('Europe/Minsk')
    ->withoutOverlapping(30)
    ->appendOutputTo(storage_path('logs/market-competitor-digest.log'));

// Автоматически поднимаем востребованные товары по свежим уникальным просмотрам,
// оценкам и отзывам. Старые просмотры имеют небольшой вес и не фиксируют выдачу навсегда.
Schedule::command('catalog:recalculate-popularity')
    ->hourlyAt(40)
    ->timezone('Europe/Minsk')
    ->withoutOverlapping(15)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/catalog-popularity.log'));

// New supplier cards inherit the same litre filter automatically. The command
// only links an explicit tank volume and ignores membranes, brackets and kits.
Schedule::command('catalog:sync-membrane-tank-volume-filter --apply')
    ->dailyAt('04:10')
    ->timezone('Europe/Minsk')
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/catalog-filter-sync.log'));

// New supplier cards in «Регуляторы» get their «Назначение» group; stray heads, valves and blowers move out.
Schedule::command('catalog:sort-boiler-automation --apply')
    ->dailyAt('04:15')
    ->timezone('Europe/Minsk')
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/catalog-filter-sync.log'));

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$supplierSyncTimezone = 'Europe/Minsk';

// Omenergo publishes a live Google Sheet. Refresh it every hour so the
// qualitative stock markers cannot become stale between daily runs. This
// maintenance never creates products or rewrites content/media.
Schedule::command('supplier:sync-omenergo --apply')
    ->hourlyAt(5)
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/omenergo-sync.log'));

// ── Русклимат: ежедневная синхронизация ──────────────────────────────────────
// Сервер cron (один раз): * * * * * cd /var/www/h209767/data/www/new.kotlov.by && /opt/alt/php83/usr/bin/php artisan schedule:run >> /dev/null 2>&1
//
// Ежедневно обновляем ТОЛЬКО цены и наличие уже связанных товаров.
// Новые связи и карточки создаются лишь отдельным ручным импортом после проверки.
// Без AI и без массовой загрузки фото — это быстро, стабильно и не зависит от API.
//
// Фото, характеристики и описания заполняются ОТДЕЛЬНО и ВРУЧНУЮ, только для
// пустых карточек, и в cron не выносятся (дорого/долго, после первого заполнения
// повторять не нужно):
//   php artisan supplier:enrich-rusklimat --skip-content   # фото + характеристики, без AI
//   php artisan supplier:enrich-rusklimat --ai-only        # AI-описания (по согласованию)
Schedule::command('supplier:sync-rusklimat-pricelist --apply --sync-retail-prices')
    ->dailyAt('07:00')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/rusklimat-sync.log'));

// BANIA: раз в сутки обновляет закупку, наличие и розничные цены по уже связанным товарам.
// Новые товары не создаются, сомнительные совпадения уходят в CSV-отчёт.
Schedule::command('supplier:sync-bania-pricelist --apply --sync-retail-prices --repair-supplier-articles --folder-url=https://drive.google.com/drive/folders/108zmF6VlM-AWiRgXaMK9BFFqgz2iAdNG')
    ->dailyAt('07:10')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/bania-pricelist-sync.log'));

// BANIA: «Наличие товара (без фото)» в папке обновляется каждые ~15 минут. Здесь — только закупка и наличие
// («Под заказ» → «Под заказ» на сайте), без розничного файла; ничего не пишет, если строки прайса не менялись.
// Розничные цены остаются за суточным запуском выше; одновременно BANIA пишет только один запуск (общая блокировка).
Schedule::command('supplier:sync-bania-pricelist --apply --stock-only --if-changed --folder-url=https://drive.google.com/drive/folders/108zmF6VlM-AWiRgXaMK9BFFqgz2iAdNG')
    ->cron('5,20,35,50 * * * *')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/bania-stock-sync.log'));

// RN-Profi: обновляем цены и наличие кусками по вкладкам Google Sheet.
// Только уже связанные товары; создание карточек и обогащение источников запускаем отдельно.
Schedule::command('supplier:sync-rn-profi-chunks --apply --sync-retail-prices --only-linked --reconcile-stale-stock')
    ->dailyAt('07:20')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/rn-profi-price-stock-sync.log'));

// Майтек Групп: каждый час, как остальные прайсы — закупка, количество, наличие и РРЦ (розница сайта = РРЦ Майтека
// там, где Майтек поставщик, и у всех ТЭНов). Новые ТЭНы создаются скрытыми до фото; остальные новинки — после проверки.
Schedule::command('supplier:sync-maitek-group --apply --sync-retail-prices --create-new-teny')
    ->hourlyAt(40)
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/maitek-group-price-stock-sync.log'));

// ООО «СаунаОпт»: двери для бани Cooper с cooper.by — розничная цена и наличие.
// Новые карточки создаются только ручным запуском с --create-new.
// Чистый берег: process a newly uploaded price list once daily, 09:00 Minsk time.
Schedule::command('supplier:sync-chisty-bereg --apply --if-new')
    ->dailyAt('09:00')
    ->timezone('Europe/Minsk')
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/chisty-bereg-sync.log'));

// New heating offers of Чистый берег become cards (bereg.by photos and specs), a batch at a time.
Schedule::command('supplier:chisty-bereg-create --limit=120 --apply')
    ->dailyAt('09:20')
    ->timezone('Europe/Minsk')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/chisty-bereg-create.log'));

// Cards made before the specs fix get the bereg.by specs; each card is tried once, so the run soon has nothing to do.
Schedule::command('supplier:chisty-bereg-create --refill-specs --limit=150 --apply')
    ->dailyAt('09:40')
    ->timezone('Europe/Minsk')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/chisty-bereg-refill-specs.log'));

// Hidden Чистый берег cards get photos from a shop page naming the item; each card is tried once.
// One light AI search a card, within the daily limit of background searches (services.ai.market_research_daily_background_limit).
Schedule::command('supplier:chisty-bereg-photos --limit=12 --apply')
    ->dailyAt('10:00')
    ->timezone('Europe/Minsk')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/chisty-bereg-photos.log'));

// Hidden Galmet and Apamet cards made from the Акватеплосервис price list look for a photo the same way.
Schedule::command('supplier:chisty-bereg-photos --supplier=akvateploservis --limit=30 --apply')
    ->dailyAt('08:40')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/galmet-photos.log'));

// The Galmet price list is in euro: after the morning NBRB rate the card prices follow it (the last uploaded file).
Schedule::command('supplier:sync-akvateploservis --apply')
    ->dailyAt('07:05')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/galmet-sync.log'));

// sbg.by (deal.by) keeps the Galmet and Apamet prices of kotlov.by (Акватеплосервис): by article or model.
Schedule::command('deal:sync-brand-prices --supplier=akvateploservis --apply')
    ->dailyAt('07:50')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/deal-galmet-prices.log'));

// Hidden BAXI, Viena and Reflex cards made from the VISTAR price list look for a photo the same way, each card once.
Schedule::command('supplier:chisty-bereg-photos --supplier=vistar --limit=30 --apply')
    ->dailyAt('09:00')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/vistar-photos.log'));

// Hidden S-TANK cards are not searched daily: the web has no photos of them. A tank takes the s-tank.ru render of its
// series (supplier:stank-series-photos --apply); the rest (FLAT, titanium anodes, thermostats, plugs) wait for the
// supplier's photos.

// Hidden Престиж Тепло cards made from the price list look for a photo the same way, 60 a day (≈380 cards in a week).
Schedule::command('supplier:chisty-bereg-photos --supplier=prestizh_teplo --limit=60 --apply')
    ->dailyAt('09:40')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/prestizh-photos.log'));

// Смолком shares its price list (stock, опт, РРЦ) as a Google Drive file: taken every morning; hidden cards made from it
// look for a photo the same way as the others, each card once.
Schedule::command('supplier:sync-smolkom --from-drive --apply')
    ->dailyAt('07:25')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/smolkom-sync.log'));

Schedule::command('supplier:sync-termteplo --apply --if-new')
    ->twiceDaily(0, 12)
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/termteplo-sync.log'));

Schedule::command('supplier:termteplo-haier-specs --apply')
    ->dailyAt('08:15')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/termteplo-specs.log'));

Schedule::command('deal:sync-brand-prices --supplier=termteplosistem --apply')
    ->dailyAt('08:25')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/termteplo-sbg.log'));

// «Ванблант» — главный поставщик Plamen: остатки из листа их Google-таблицы, розница с сайта pechibani.by
// (цена карточки), закупка = розница −20 %. Каждые 2 часа; после Лигмета (09:30) снова ставит розницу pechibani.
Schedule::command('supplier:sync-vanblant --brand=plamen --apply')
    ->cron('45 8-20/2 * * *')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/vanblant-sync.log'));

// ООО «БЛК7» (b2b.blk7.by): Lavoro stock, retail and wholesale prices from the open brand page, every 3 hours.
Schedule::command('supplier:sync-blk7 --brand=lavoro --apply')
    ->cron('35 7-21/3 * * *')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/blk7-sync.log'));

// smolcom.by has the photos of every colour under the price list article: taken first, the web search is the fallback.
Schedule::command('supplier:smolkom-site-photos --apply')
    ->dailyAt('07:40')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/smolkom-site-photos.log'));

Schedule::command('supplier:chisty-bereg-photos --supplier=smolkom --limit=30 --apply')
    ->dailyAt('09:20')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/smolkom-photos.log'));

// Hidden Fireway cards made from the Камин-профессионал price list look for a photo the same way, each card once.
Schedule::command('supplier:chisty-bereg-photos --supplier=kaminproff --limit=30 --apply')
    ->dailyAt('08:20')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/fireway-photos.log'));

// sbg.by (deal.by) keeps the Fireway prices of kotlov.by (Камин-профессионал): shop items found by the model.
Schedule::command('deal:sync-brand-prices --supplier=kaminproff --apply')
    ->dailyAt('07:45')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/deal-fireway-prices.log'));

// sbg.by (deal.by) keeps the Мета-Бел prices of kotlov.by: shop items found by the model of the name.
Schedule::command('deal:sync-brand-prices --supplier=metabel --apply')
    ->dailyAt('07:55')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/deal-metabel-prices.log'));

// sbg.by (deal.by) keeps the Лигмет prices of kotlov.by, after the 09:30 price-list sync and the 10:15 enrichment.
Schedule::command('deal:sync-brand-prices --supplier=ligmet --apply')
    ->dailyAt('10:40')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/deal-ligmet-prices.log'));

// sbg.by (deal.by) keeps the ЭкоКамин prices of kotlov.by, promotional ones included (rouble offers of СанБизнесГруп).
Schedule::command('deal:sync-brand-prices --supplier=sanbusinessgroup --apply')
    ->dailyAt('10:50')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/deal-ecokamin-prices.log'));

// sbg.by (deal.by) keeps the ProMetall prices of kotlov.by: shop items found by the manufacturer article.
Schedule::command('deal:sync-brand-prices --supplier=prometall --apply')
    ->dailyAt('07:40')
    ->withoutOverlapping(60)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/deal-prometall-prices.log'));

// Whole sbg.by catalog: exact one-to-one identities, verified retail prices, no fuzzy model matches.
Schedule::command('deal:sync-catalog-prices --apply')
    ->hourlyAt(20)
    ->withoutOverlapping(120)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/deal-catalog-prices.log'));

// Cards whose Чистый берег РРЦ equals опт get the market retail price (web research, a few cards at a time).
// Each card is researched again after 90 days; one daily batch, at most 10 searches.
Schedule::command('supplier:chisty-bereg-market-prices --limit=10 --recheck-days=90 --apply')
    ->dailyAt('10:20')
    ->timezone('Europe/Minsk')
    ->withoutOverlapping(120)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/chisty-bereg-market.log'));

Schedule::command('supplier:sync-cooper-doors --apply')
    ->dailyAt('07:50')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/saunaopt-cooper-doors-sync.log'));

// Термокрафт: live-прайс UNIVAT и ТЭНов TENKO/СТЭН. Новые карточки
// создаются только в первом проверенном ручном запуске; cron обновляет связи.
Schedule::command('supplier:sync-thermokraft --apply --all-sheets --sync-retail-prices')
    ->hourlyAt(15)
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/thermokraft-price-stock-sync.log'));

// ТД «АТМОС» (price.teplota.by): опт, РРЦ и «на складе»/«под заказ» для
// привязанных карточек. Новые карточки — только catalog:publish-atmos-cards.
Schedule::command('supplier:sync-atmos --apply --sync-retail-prices')
    ->hourlyAt(25)
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/atmos-price-stock-sync.log'));

// ООО «Теплошоп» (BIOTEP): the newest Prajs-Teploshop xlsx on biodom.by,
// uploaded every few months. Retail follows the RRP for BIOTEP only (sole supplier).
Schedule::command('supplier:sync-teploshop --apply --sync-retail-prices --retail-family=biotep')
    ->dailyAt('07:40')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/teploshop-price-sync.log'));

// ООО «Кипер Трэйд» (kiper.by): dealer cost and stock for batteries and UPS; the Kiper retail goes on cards
// with no other supplier. Rows without a card stay as offers for supplier:kiper-create.
Schedule::command('supplier:sync-kiper --apply --sync-retail-prices')
    ->dailyAt('07:35')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/kiper-price-sync.log'));

// TENKO: enrich only manually verified exact modifications from the official
// manufacturer catalogue. Small batches avoid accidental broad replacements.
Schedule::command('supplier:enrich-thermokraft-official --apply --limit=3')
    ->dailyAt('08:35')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/thermokraft-official-enrichment.log'));

// Thermostudio: frequent safe price/stock refresh for already linked products only.
Schedule::command('supplier:sync-thermostudio-pricelist --apply --only-linked --sync-retail-prices --mark-missing')
    ->hourlyAt(20)
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/thermostudio-pricelist-sync.log'));

// Akvatermex: safe daily price/stock refresh for already linked Thermex group products only.
Schedule::command('supplier:sync-akvatermex --apply --only-linked --sync-retail-prices --prefer-teplodvor-source')
    ->dailyAt('08:00')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/akvatermex-pricelist-sync.log'));

// Лигмет: ежедневно обновляем цены и остатки всего каталога.
// Поставщик заменяет файл в общей папке, поэтому каждый запуск сам выбирает
// самый свежий XLS/XLSX (отчёт об остатках создаётся около 08:50, поэтому
// запуск в 09:30, а не раньше). Новые позиции получают непубличные карточки и
// постоянную связь по артикулу; публикация — после фото и проверки контента.
Schedule::command('supplier:sync-ligmet --apply --all-categories --create-new --link-existing-suggestions --min-suggestion-score=99.9 --folder-url=https://drive.google.com/drive/folders/1pQQRGMKBEHHEjUF3AYsi_dTvlxxTFxzz')
    ->dailyAt('09:30')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/ligmet-sync.log'));

// Страховка витрины: печи без активной связи с поставщиком не должны
// показывать устаревшие цены или неподтверждённое наличие.
Schedule::command('supplier:reconcile-availability --apply')
    ->hourlyAt(20)
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/supplier-availability-reconcile.log'));

// Лигмет: печи, которых нет в прайсе, но есть на витрине 100kaminov.by, — только
// бренды, которых нет в прайсе (у Kratki/MBS/Blist/Panadero на витрине цветовые
// варианты уже существующих карточек). Карточка скрытая, enrich ниже её публикует.
Schedule::command('supplier:create-100kaminov-cards --apply --sleep=3000 --snapshot-fallback=database/data/100kaminov_snapshot.json --brands=Берёзка,Stoker,Plamen,Bella_Thalia,Astov,Согрей,Ферингер,Feringer,Омега,Эверест,Everest,Варвара')
    ->dailyAt('09:50')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/create-100kaminov-cards.log'));

// Витрина банит частые запросы с нашего сервера: раз в сутки пробуем живой сайт
// с паузой 3 с, при отказе — снимок database/data/100kaminov_snapshot.json
// (пересобирается локально: supplier:enrich-100kaminov --write-snapshot=…).
// Лигмет: новые карточки из прайса создаются скрытыми; с витрины 100kaminov.by
// (по артикулу прайса) берём фото, характеристики и описание и публикуем
// карточку, как только у неё появилось фото.
Schedule::command('supplier:enrich-100kaminov --apply --publish --pending --sleep=3000 --snapshot=database/data/100kaminov_snapshot.json')
    ->dailyAt('10:15')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/enrich-100kaminov.log'));

// ТСК Насосы: цены и наличие только из выгрузки кабинета tsk-nasosy.by (живые
// остатки) — каждый час днём. Без сохранённой ссылки ничего не запускается.
Schedule::command('supplier:sync-tsk-nasosy --apply --source=export')
    ->cron('20 7-20 * * *')
    ->timezone($supplierSyncTimezone)
    ->when(fn (): bool => app(TskExportLink::class)->enabled())
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/tsk-nasosy-sync.log'));

// Курсы НБРБ: ежедневно загружаем EUR/USD/RUB и пересчитываем BYN цены
// для поставщиков с иностранной валютой (S-TANK и др.).
Schedule::command('currency:fetch-nbrb-rates')
    ->dailyAt('06:55')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/nbrb-rates.log'));

// ГазКотелБел (ЖИТОМИР / GKB): ежедневно обновляем цены, остатки и РРЦ.
// Прайс в BYN — конвертация не нужна.
Schedule::command('supplier:sync-gazkotelbel --apply')
    ->dailyAt('08:30')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/gazkotelbel-sync.log'));

// СВАГ Груп / TATRA / SVAH / HOT: партнёрская цена, отпускная цена и точный остаток
// из последнего загруженного XLS/XLSX. Новый файл сначала применяется вручную
// с --price-file; после успешной проверки он становится источником daily-sync.
// Новые позиции создаются автоматически как непубличные карточки-черновики.
Schedule::command('supplier:sync-svah-group --apply --sync-retail-prices')
    ->dailyAt('08:35')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/svah-group-price-stock-sync.log'));

// TM Management: once a day refresh all price-list sheets in one run.
// This also keeps the synchronization journal concise: one supplier entry per day.
Schedule::command('supplier:sync-tm-management --apply')
    ->dailyAt('08:40')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(180)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/tm-management-sync.log'));

// Product pages from the supplier catalogue contain richer photos and
// specifications than the compact price export. Refresh one brand per night
// so the catalogue grows without one long network-heavy job.
foreach ([
    1 => 'De Dietrich',
    2 => 'Shinhoo',
    3 => 'SFA',
    4 => 'Джилекс',
    5 => 'Watrix',
] as $weekday => $brand) {
    Schedule::command('supplier:enrich-tm-tmarket', ['--apply' => true, '--brand' => $brand])
        ->weeklyOn($weekday, '03:20')
        ->timezone($supplierSyncTimezone)
        ->withoutOverlapping(240)
        ->runInBackground()
        ->appendOutputTo(storage_path('logs/tm-management-enrichment.log'));
}

Schedule::command('supplier:enrich-tm-workbook', ['--apply' => true])
    ->weeklyOn(7, '02:40')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(240)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/tm-management-workbook.log'));

// S-TANK: daily refresh after the NBRB rate and the main supplier chain.
// Price-list values are maintained in EUR; the command recalculates the BYN retail price.
Schedule::command('supplier:sync-stank')
    ->dailyAt('08:50')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/stank-sync.log'));

// VENMA pellet burners from Dom kotlov: storefront retail price stays equal
// to the public source price; procurement is stored separately with 15% discount.
Schedule::command('supplier:sync-domkotlov-venma --apply')
    ->dailyAt('09:00')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping(120)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/domkotlov-venma-sync.log'));

// Акции поставщиков со сроком: после даты окончания возвращаем обычную цену.
// Supplier cards hidden for lack of a photo come back as soon as one is found.
Schedule::command('catalog:hide-cards-awaiting-photos --publish --apply')
    ->everyTenMinutes()
    ->withoutOverlapping(30)
    ->appendOutputTo(storage_path('logs/awaiting-photos.log'));

// Cards a manager created from a supplier offer in a КП: AI description.
Schedule::command('catalog:finish-offer-cards')
    ->cron('3,18,33,48 * * * *')
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/offer-cards.log'));

// ЭкоКамин, January 2027: right after the expiry job the December-only offers get their January price (1 January) and
// the «Новогодний подарок» fireplace returns to −25% (16 January). Idempotent, so the whole day is covered.
Schedule::command('catalog:apply-ecokamin-december-sale --apply')
    ->hourlyAt(10)
    ->timezone('Europe/Minsk')
    ->when(fn (): bool => in_array(now('Europe/Minsk')->toDateString(), ['2027-01-01', '2027-01-16'], true))
    ->withoutOverlapping(30);

Schedule::command('catalog:expire-sale-campaigns --apply')
    ->hourlyAt(5)
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/catalog-sale-campaigns.log'));

// После всех основных прайсов страховка блокирует оформление товара, если
// розница оказалась ниже закупки, маржа упала ниже минимума или цена выглядит
// кратно завышенной. Цена не переписывается автоматически: менеджер видит
// карточку, но продажа ждёт подтверждения.
Schedule::command('catalog:enforce-price-integrity-safety --apply')
    ->hourlyAt(45)
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/catalog-price-safety.log'));

// Сначала возвращаем проверенные факты производителей, затем приводим их к
// единому фильтру площади. Объём переводится в ориентировочную площадь только
// по утверждённой высоте потолка 2,5 м; мощность для этого не используется.
Schedule::command('catalog:apply-official-stove-heating-areas --apply')
    ->dailyAt('09:04')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/stove-official-heating-areas.log'));

Schedule::command('catalog:apply-official-stove-heating-volumes --apply')
    ->dailyAt('09:05')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/stove-official-heating-volumes.log'));

Schedule::command('catalog:normalize-stove-heating-areas --apply --sample=0')
    ->dailyAt('09:06')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/stove-heating-area-normalization.log'));

Schedule::command('catalog:normalize-stove-materials --apply --sample=0')
    ->dailyAt('09:10')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/stove-material-normalization.log'));

// Новые импорты иногда добавляют числовые характеристики, но не создают
// привязку к select-диапазонам каталога. Восстанавливаем только однозначные
// значения мощности/площади; площадь из мощности не вычисляем.
Schedule::command('catalog:sync-boiler-range-filters --apply --sample=0')
    ->dailyAt('09:15')
    ->timezone($supplierSyncTimezone)
    ->withoutOverlapping()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/boiler-range-filters.log'));

Artisan::command('partners:evaluate-levels', function (): void {
    if (! PartnerProgramLevel::query()->where('is_active', true)->exists()) {
        return;
    }

    $evaluator = app(PartnerLevelEvaluator::class);
    B2bClient::query()->where('status', 'approved')
        ->eachById(fn ($client) => $evaluator->evaluate($client));
})->purpose('Recalculate B2B partner levels');

Schedule::command('partners:evaluate-levels')->hourly()->withoutOverlapping();

Artisan::command('orders:notify-control', function (OrderDealControlNotifier $notifier): void {
    $this->info('Заказов с напоминанием: '.$notifier->notify());
})->purpose('Remind responsible managers about due order follow-ups');

Schedule::command('orders:notify-control')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('orders:remind-stale {--dry-run}', function (StaleOrderFollowUpReminder $reminders): void {
    if ($this->option('dry-run')) {
        $stats = $reminders->preview();
        $this->info('Зависших заказов: '.$stats['orders'].' · получателей: '.$stats['recipients']);

        return;
    }

    $this->info('Сводок о зависших заказах: '.$reminders->notify());
})->purpose('Remind responsible CRM staff about stale orders');

Schedule::command('orders:remind-stale')
    ->timezone(StaleOrderFollowUpReminder::TIMEZONE)
    ->cron('0 10,13,16 * * 1-5')
    ->withoutOverlapping();

Artisan::command('orders:remind-onec-posting', function (OneCPostingReminder $reminders): void {
    $this->info('Заказов, требующих проведения в 1С: '.$reminders->syncOpen());
})->purpose('Maintain deduplicated internal reminders to post customer orders in 1C');

Schedule::command('orders:remind-onec-posting')->everyThirtyMinutes()->withoutOverlapping();

Schedule::command('requests:check-arrivals')->everyFiveMinutes()->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/request-arrivals.log'));

Artisan::command('b2b:expire-reservations', function (StaffSelectionReservation $reservations): void {
    $this->info('Снято истёкших резервов: '.$reservations->expire());
})->purpose('Release expired internal B2B reservations');

Schedule::command('b2b:expire-reservations')->everyFiveMinutes()->withoutOverlapping(10);

Artisan::command('orders:send-status-sms', function (OrderStatusSmsNotifier $notifier): void {
    $this->info('СМС о заказах принято SMS.BY: '.$notifier->sendPending());
})->purpose('Send order status SMS to customers');

Schedule::command('orders:send-status-sms')->everyMinute()->withoutOverlapping(15)->runInBackground();

// New requests for installation are offered to the matching installers by e-mail (the first three who take one get the contacts).
Schedule::command('installers:send-leads')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/installer-leads.log'));

// The 1C exchange matches by name only new or changed rows (a full pass outlived the web request); the
// suggestions of the rest are refreshed at night, when new site cards may have appeared.
Schedule::command('integration:rematch-source onec')
    ->dailyAt('03:40')
    ->withoutOverlapping(120)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/integration-rematch.log'));

// «Мост 1С»: the site learns which of the documents the agent created the accountant has posted.
Schedule::command('onec:check-documents')
    ->timezone(OneCReadWindow::TIMEZONE)
    ->everyThirtyMinutes()
    ->when(fn (): bool => OneCReadWindow::isOpen())
    ->withoutOverlapping(10);

// All automatic 1C reads, including the fallback agent poll, use 09:00–18:00 Minsk daily.
// Reference and catalog reads start after the office opens; recent orders refresh hourly.
Schedule::command('onec:sync-references')
    ->timezone(OneCReadWindow::TIMEZONE)
    ->dailyAt('09:05')
    ->when(fn (): bool => OneCReadWindow::isOpen())
    ->withoutOverlapping(10);
Schedule::command('onec:sync-references --orders-only --days=3')
    ->timezone(OneCReadWindow::TIMEZONE)
    ->hourlyAt(20)
    ->when(fn (): bool => OneCReadWindow::isOpen())
    ->withoutOverlapping(10);

// «Мост 1С»: retail and wholesale prices of 1C — the 1C retail price is the price of the site card.
Schedule::command('onec:sync-prices')
    ->timezone(OneCReadWindow::TIMEZONE)
    ->cron('15,45 9-17 * * *')
    ->when(fn (): bool => OneCReadWindow::isOpen())
    ->withoutOverlapping(10);

// Ozon → /admin/ozon: state of our goods and new orders (announced in the orders chat). Reads only.
Schedule::command('ozon:pull')
    ->everyTenMinutes()
    ->when(fn (): bool => app(\App\Services\Marketplaces\Ozon\OzonClient::class)->isConfigured())
    ->withoutOverlapping(10)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/ozon-pull.log'));

// Free stock of our own 1C warehouse → Ozon (FBS), only the goods of database/data/ozon_products.json.
Schedule::command('ozon:sync-stock --apply')
    ->everyTenMinutes()
    ->when(fn (): bool => (bool) config('services.ozon.stock_sync_enabled') && (int) config('services.ozon.warehouse_id') > 0)
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/ozon-stock.log'));

// «Мост 1С»: stock and reserve of the selling warehouse, read-only.
Schedule::command('onec:sync-stock')
    ->timezone(OneCReadWindow::TIMEZONE)
    ->everyThirtyMinutes()
    ->when(fn (): bool => OneCReadWindow::isOpen())
    ->withoutOverlapping(10);

// The site and Ozon sell by this stock: the orders chat is told when it stops coming.
Schedule::command('onec:watch-stock')
    ->timezone(OneCReadWindow::TIMEZONE)
    ->everyTenMinutes()
    ->when(fn (): bool => OneCReadWindow::isOpen())
    ->withoutOverlapping(10);

// «Мост 1С»: the cost of cards after the purchases posted in 1C (the last 10 days, every morning).
Schedule::command('onec:sync-purchases --days=10')
    ->timezone(OneCReadWindow::TIMEZONE)
    ->dailyAt('09:20')
    ->when(fn (): bool => OneCReadWindow::isOpen())
    ->withoutOverlapping(10);

// «Мост 1С»: the whole 1C nomenclature (items, groups, links with cards) every morning.
Schedule::command('onec:sync-items')
    ->timezone(OneCReadWindow::TIMEZONE)
    ->dailyAt('09:10')
    ->when(fn (): bool => OneCReadWindow::isOpen())
    ->withoutOverlapping(10);

// Poll only existing due claims; never create or accept a claim in the scheduler.
Schedule::command('yandex:sync-shipments --limit=50')->everyFiveMinutes()->withoutOverlapping(10)->runInBackground();

// Disabled by default; recovery is server-side and never depends on Telegram or an open browser.
Schedule::command('crm:assistant-dispatch')->everyMinute()->withoutOverlapping(5);

Schedule::command('queue:work --queue=office-assistant --stop-when-empty --max-time=50 --tries=3')
    ->everyMinute()->withoutOverlapping(3)->runInBackground()
    ->when(fn (): bool => config('office_assistant.enabled', false) && app(AssistantOwnership::class)->running());

// The Чистый берег import from mail: off unless CRM_BEREG_MAIL_IMPORT; apart from the assistant's global pause.
// Own connection (retry_after 2400 s > --timeout 1800 s); the mutex outlives one import.
Schedule::command('queue:work supplier-mail --queue=supplier-mail --stop-when-empty --max-time=50 --timeout=1800')
    ->everyMinute()->withoutOverlapping(40)->runInBackground()
    ->when(fn (): bool => BeregMailStockImport::enabled());

// Mail-intent pilot is off by default. Monitoring does not dispatch or reanalyse the backlog.
Schedule::command('crm:mail-price-watch --notify')->hourly()->withoutOverlapping(10)
    ->when(fn (): bool => config('mail_intent.enabled') && config('mail_intent.price_alerts_enabled'));

// Separate five-message trial only; never resumes dispatch or drains the general queue.
Schedule::command('crm:assistant-pilot-autostart --run')
    ->everyMinute()->withoutOverlapping(10)->runInBackground()
    ->when(fn (): bool => config('office_assistant.pilot_autostart.enabled', false));

// Outbound wake-ups only. No getUpdates, webhook replacement, model run or old assistant resume.
Schedule::command('crm:dot-signals --limit=10')->everyMinute()->withoutOverlapping(3)->runInBackground()
    ->when(fn (): bool => \Illuminate\Support\Facades\Schema::hasTable('dot_review_connections')
        && \App\Models\DotReviewConnection::settings()->enabled);
