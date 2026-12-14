<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Product;
use App\Services\SupplierProductAvailabilityService;
use App\Services\Suppliers\TskExportLink;
use App\Support\Catalog\TskPumpClassifier;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Synchronise ТСК Насосы (aqualider.by) prices & stock with KOTLOV.
 *
 * Reads the personal JSON export from the tsk-nasosy.by cabinet (when enabled in
 * the supplier card) or the old Google Sheet, links rows to existing products and (with
 * --create-new) creates missing ones. Modeled on supplier:sync-rusklimat.
 *
 *   php artisan supplier:sync-tsk-nasosy --dry-run
 *   php artisan supplier:sync-tsk-nasosy --apply --create-new
 *
 * Pricing: «Опт 1 с НДС» = our purchase price → supplier_products.price/price_byn.
 * «МРЦ с НДС» = recommended retail → products.price for matched and newly created products.
 * Stock «под заказ …» → preorder (supplier_products.in_stock = false).
 */
class SyncTskNasosyCommand extends Command
{
    protected $signature = 'supplier:sync-tsk-nasosy
        {--dry-run : Preview, write nothing}
        {--apply : Write changes}
        {--limit= : Process only the first N data rows}
        {--stock-file= : Local CSV/XLSX path (skips Google Sheet download)}
        {--source=auto : auto (cabinet export when its link is saved in the supplier card, else Google Sheet) | export | sheet}
        {--export-file= : Local JSON export file (checks and tests)}
        {--sheet-url= : Override the default Google Sheet URL}
        {--category-id= : Restrict matching, updates and missing-row deactivation to one product category}
        {--in-stock-only : Create products only for rows «в наличии» (skip preorder/out)}
        {--create-new : Create products for rows with no match}
        {--create-brand= : With --create-new: only rows of this brand (e.g. WELLMIX)}
        {--create-with-aqualider : With --create-new: only rows that have a card on aqualider.by (photos and specs to enrich from)}
        {--create-categories= : With --create-new: only rows classified into these category slugs (comma-separated)}
        {--create-exclude-brands= : With --create-new: skip these brands (comma-separated, e.g. armature and fittings)}
        {--trace=* : Product ids: print their model key and the price rows with the same model numbers}';

    protected $description = 'Sync ТСК Насосы prices & stock from Google Sheets into supplier_products.';

    private const SUPPLIER_CODE = 'tsk_nasosy';

    private const SUPPLIER_NAME = 'ТСК Насосы';

    private const SYNC_KEY = 'tsk_nasosy_stock';

    private const SOURCE_URL = 'https://aqualider.by/';

    private const DEFAULT_SHEET_URL = 'https://docs.google.com/spreadsheets/d/1d1gN9MI_MNhwnfP0Q1kqZ-29JSKHgSRn_1pre9XduPA/edit';

    private const SHEET_CACHE_PATH = 'supplier-cache/tsk-nasosy.xlsx';

    /** A complete export holds ~8 300 items, ~7 700 priced: anything far below is a broken file. */
    private const EXPORT_MIN_PRICED_ROWS = 3000;

    private const EXPORT_MAX_AGE_HOURS = 48;

    private string $source = 'sheet';

    /**
     * Hidden full 1C export of the workbook (artikul, brand, nomenclature, Опт 1,
     * retail, Minsk stock). Holds models missing from the visible tabs (e.g.
     * UNIPUMP AUTO QB 70); read last so the visible tabs keep priority.
     */
    private const FULL_EXPORT_SHEET = 'Лист1';

    /**
     * Fixed column layout of the «Одним листом» tab — the CSV export has NO text
     * header row (column captions are frozen labels), so we map by position.
     */
    private const COLS = [
        'article' => 0,  // Артикул
        'brand' => 2,  // Бренд
        'name' => 3,  // Модель
        'price' => 13, // Опт 1 с НДС (закупка)
        'retail_price' => 15, // МРЦ с НДС
        'status' => 16, // Наличие в Минске
    ];

    /** Stable fallbacks for installations that have not yet seeded the slugs. */
    private const CATEGORY_FALLBACKS = [
        'membrannyie-baki' => 89,
        'drenajnyie' => 265,
        'tsirkulyatsionnyie' => 60,
        'poverhnostnyie' => 249,
        'nasosnyie-stantsii' => 251,
        'skvajinnye-nasosy' => 272,
        'komplektuyushchie-dlya-nasosov' => 246,
        'vodosnabzhenie' => 246,
        // Industrial pump subcategories (2026_10_23 migration); parents as fallback.
        'mnogostupenchatye-nasosy' => 249,
        'konsolnye-i-monoblochnye-nasosy' => 249,
        'in-lain-nasosy' => 60,
        'kanalizatsionnye-nasosy-sukhoy-ustanovki' => 265,
    ];

    private array $indexBySupplierArticle = [];

    private array $indexBySku = [];

    /** @var array<int, string> product id => name, for checking old article links */
    private array $nameById = [];

    private array $supplyById = [];

    private int $supplierId = 0;

    /** @var array<string, int|null>|null supplier article => linked product id (null: unlinked offer) */
    private ?array $offerLinks = null;

    /** @var array<string, int> article => card of an old link that names another model */
    private array $staleArticles = [];

    private array $indexByBrandModel = [];

    private array $brandById = [];

    private array $brandByName = [];

    /** model keys shared by several cards: [brandId][model] => product ids */
    private array $modelCollisions = [];

    private array $categoryIdBySlug = [];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply') && ! $this->option('dry-run');
        $createNew = (bool) $this->option('create-new');
        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : null;
        $categoryId = $this->option('category-id') !== null ? (int) $this->option('category-id') : null;

        $this->line($apply
            ? '<fg=red;options=bold>APPLY: database will be updated.</>'
            : '<fg=yellow;options=bold>DRY RUN: database will not be changed.</>');

        // ── Collect rows ──────────────────────────────────────────────────────────
        $file = $this->option('stock-file');
        $sourceOption = (string) ($this->option('source') ?: 'auto');
        if (! in_array($sourceOption, ['auto', 'export', 'sheet'], true)) {
            $this->error("Unknown --source={$sourceOption} (auto|export|sheet).");

            return self::FAILURE;
        }
        $useExport = $file === null && ($this->option('export-file') !== null || $sourceOption === 'export'
            || ($sourceOption === 'auto' && app(TskExportLink::class)->enabled()));
        if ($useExport) {
            try {
                $rows = $this->readExport();
            } catch (\RuntimeException $e) {
                $this->error('Выгрузка ТСК не принята: '.$e->getMessage());
                $this->line('metric.tsk_sync.export_rejected=1');

                return self::FAILURE;
            }
            $this->source = 'export';
        } elseif ($file !== null) {
            if (! file_exists($file)) {
                $this->error("File not found: {$file}");

                return self::FAILURE;
            }
            try {
                $rows = $this->parseFile($file);
            } catch (\Throwable $e) {
                $this->error('Parse failed: '.$e->getMessage());

                return self::FAILURE;
            }
        } else {
            // Light per-tab CSV crawl of the whole workbook (assortment is split
            // across many tabs; avoids the heavy XLSX load).
            try {
                $rows = $this->downloadAllTabs($this->option('sheet-url') ?: self::DEFAULT_SHEET_URL);
            } catch (\RuntimeException $e) {
                $this->error('Download failed: '.$e->getMessage());

                return self::FAILURE;
            }
        }

        $this->info(sprintf('Parsed %d data rows (source: %s)', count($rows), $this->source));
        $this->line('metric.tsk_sync.source_export='.($this->source === 'export' ? 1 : 0));
        if ($limit) {
            $rows = array_slice($rows, 0, $limit);
        }
        if ($rows === []) {
            $this->warn('No data rows detected — check the sheet structure / columns.');

            return self::SUCCESS;
        }

        $this->buildIndex();
        $classified = array_map(fn ($r) => $this->classify($r), $rows);
        if ($categoryId !== null) {
            if ($categoryId <= 0 || ! DB::table('categories')->where('id', $categoryId)->exists()) {
                $this->error("Unknown --category-id={$categoryId}.");

                return self::FAILURE;
            }
            $classified = $this->scopeRowsToCategory($classified, $categoryId);
            $this->info(sprintf('Category scope %d: %d price rows', $categoryId, count($classified)));
        }

        $this->trace($classified);
        $this->auditPriceVisibility($classified);

        return $apply
            ? $this->applyChanges($classified, $createNew, $categoryId)
            : $this->showDryRun($classified);
    }

    private function scopeRowsToCategory(array $rows, int $categoryId): array
    {
        $matchedIds = array_values(array_unique(array_filter(array_map(
            fn ($row) => $row['matched_product_id'] ?? null,
            $rows
        ))));
        $allowedIds = $matchedIds === [] ? [] : DB::table('products')
            ->where('category_id', $categoryId)
            ->whereIn('id', $matchedIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->flip()
            ->all();

        return array_values(array_filter($rows, function (array $row) use ($categoryId, $allowedIds): bool {
            $matchedId = $row['matched_product_id'] ?? null;

            return $matchedId !== null
                ? isset($allowedIds[(int) $matchedId])
                : (int) ($row['resolved_category_id'] ?? 0) === $categoryId;
        }));
    }

    // ── Cabinet export (tsk-nasosy.by «Выгрузка товаров», JSON) ──────────────────

    /** @return array<int, array<string, mixed>> */
    private function readExport(): array
    {
        $file = $this->option('export-file');
        if ($file !== null) {
            if (! is_file($file)) {
                throw new \RuntimeException('файл не найден.');
            }
            $body = (string) file_get_contents($file);
        } else {
            $url = app(TskExportLink::class)->url();
            if (! TskExportLink::isValidUrl($url)) {
                throw new \RuntimeException('ссылка не сохранена — карточка поставщика «ТСК Насосы» → «Ссылка выгрузки ТСК».');
            }
            // The link is a credential: never let it reach the output or the log.
            try {
                $response = Http::timeout(90)->retry(3, 5000, throw: false)->accept('application/json')->get($url);
            } catch (\Throwable) {
                throw new \RuntimeException('сайт ТСК не ответил.');
            }
            if (! $response->successful()) {
                throw new \RuntimeException("сайт ТСК ответил {$response->status()}; если ссылку перевыпустили — вставьте новую в карточке поставщика.");
            }
            $body = $response->body();
        }

        return $this->parseExport($body);
    }

    /** @return array<int, array<string, mixed>> */
    public function parseExport(string $body): array
    {
        try {
            $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('не JSON.');
        }
        $products = $data['products'] ?? null;
        if (! is_array($products) || ! array_is_list($products)) {
            throw new \RuntimeException('нет списка products.');
        }
        if (isset($data['count']) && (int) $data['count'] !== count($products)) {
            throw new \RuntimeException(sprintf('файл обрезан: заявлено %d, получено %d.', (int) $data['count'], count($products)));
        }
        $generated = isset($data['generated_at']) ? strtotime((string) $data['generated_at']) : false;
        if ($generated === false || $generated < time() - self::EXPORT_MAX_AGE_HOURS * 3600) {
            throw new \RuntimeException('выгрузка устарела или без даты (generated_at).');
        }
        if (strtoupper((string) ($data['currency'] ?? 'BYN')) !== 'BYN') {
            throw new \RuntimeException('валюта не BYN.');
        }

        $rows = [];
        $seen = [];
        $metrics = ['items' => count($products), 'unpriced' => 0, 'available' => 0, 'preorder' => 0, 'unavailable' => 0];
        foreach ($products as $item) {
            $article = $this->clean((string) ($item['article'] ?? ''));
            $price = is_numeric($item['price'] ?? null) ? (float) $item['price'] : 0.0;
            if ($article === '' || $price <= 0) {
                $metrics['unpriced']++;

                continue;
            }
            $norm = $this->normArticle($article);
            if (isset($seen[$norm])) {
                continue;
            }
            $seen[$norm] = true;
            $stockQty = max(0, (int) ($item['stock'] ?? 0));
            $leadTime = $this->clean((string) ($item['lead_time'] ?? ''));
            if (($item['available'] ?? false) === true && $stockQty > 0) {
                $stock = ['status' => 'in_stock', 'in_stock' => true, 'delivery_days' => 0];
                $text = "в наличии в Минске: {$stockQty} шт.";
                $metrics['available']++;
            } elseif ($leadTime !== '') {
                $stock = ['status' => 'preorder', 'in_stock' => false, 'delivery_days' => $this->leadTimeDays($leadTime)];
                $text = "под заказ, срок {$leadTime}";
                $metrics['preorder']++;
            } else {
                $stock = ['status' => 'out_of_stock', 'in_stock' => false, 'delivery_days' => null];
                $text = 'нет в наличии';
                $metrics['unavailable']++;
            }
            $retail = is_numeric($item['retail_price'] ?? null) && (float) $item['retail_price'] > 0 ? (float) $item['retail_price'] : null;
            $rows[] = [
                'article' => $article,
                'norm_article' => $norm,
                'brand' => $this->clean((string) ($item['brand'] ?? '')),
                'name' => $this->clean((string) ($item['name'] ?? '')),
                'price' => $price,
                'retail_price' => $retail,
                'status_text' => $text,
                'export_stock' => $stock,
                'stock_qty' => $stockQty,
                'lead_time' => $leadTime !== '' ? $leadTime : null,
                'barcode' => filled($item['barcode'] ?? null) ? (string) $item['barcode'] : null,
                'source' => 'tsk_export',
            ];
        }
        if (count($rows) < (int) config('services.tsk_nasosy.export_min_priced_rows', self::EXPORT_MIN_PRICED_ROWS)) {
            throw new \RuntimeException(sprintf('слишком мало позиций с ценой: %d.', count($rows)));
        }
        foreach ($metrics as $name => $value) {
            $this->line("metric.tsk_sync.export_{$name}={$value}");
        }
        $this->detectedColumns = ['article' => 0, 'brand' => 0, 'name' => 0, 'price' => 0, 'retail_price' => 0, 'status' => 0];

        return $rows;
    }

    /** «1-2 нед.» → 14, «3-4 мес.» → 120: the longest promised term. */
    private function leadTimeDays(string $leadTime): ?int
    {
        if (! preg_match_all('/\d+/', $leadTime, $m)) {
            return null;
        }
        $n = max(array_map('intval', $m[0]));
        $t = mb_strtolower($leadTime);

        return match (true) {
            str_contains($t, 'мес') => $n * 30,
            str_contains($t, 'нед') => $n * 7,
            str_contains($t, 'дн') => $n,
            default => null,
        };
    }

    /** Dry run: how the new rows differ from what the catalogue holds now. */
    private function compareWithStoredLinks(array $rows): void
    {
        $sid = $this->supplierId();
        if ($sid <= 0) {
            return;
        }
        $byArticle = [];
        foreach ($rows as $r) {
            $byArticle[$r['norm_article']] = $r;
        }
        $m = ['linked' => 0, 'linked_missing' => 0, 'linked_missing_in_stock' => 0, 'price_changed' => 0, 'price_up' => 0,
            'price_down' => 0, 'stock_changed' => 0, 'retail_changed' => 0];
        DB::table('supplier_products as sp')->join('products as p', 'p.id', '=', 'sp.product_id')
            ->where('sp.supplier_id', $sid)->where('p.is_archived', false)
            ->get(['sp.supplier_article', 'sp.price_byn', 'sp.in_stock', 'p.price as retail'])
            ->each(function ($sp) use ($byArticle, &$m): void {
                $m['linked']++;
                $row = $byArticle[$this->normArticle((string) $sp->supplier_article)] ?? null;
                if ($row === null) {
                    $m['linked_missing']++;
                    $m['linked_missing_in_stock'] += (int) (bool) $sp->in_stock;

                    return;
                }
                $delta = (float) $row['price'] - (float) $sp->price_byn;
                if (abs($delta) > 0.009) {
                    $m['price_changed']++;
                    $m[$delta > 0 ? 'price_up' : 'price_down']++;
                }
                $m['stock_changed'] += (int) ((bool) $sp->in_stock !== (bool) $row['stock']['in_stock']);
                $m['retail_changed'] += (int) ($row['retail_price'] !== null && abs((float) $row['retail_price'] - (float) $sp->retail) > 0.009);
            });
        $this->info('Сравнение с текущими привязками ТСК:');
        $this->table(['метрика', 'кол-во'], array_map(fn ($k, $v) => [$k, $v], array_keys($m), array_values($m)));
        foreach ($m as $name => $value) {
            $this->line("metric.tsk_sync.diff_{$name}={$value}");
        }
    }

    // ── Workbook download: per-tab CSV crawl (light, no XLSX) ─────────────────────

    /** Crawl every tab of the workbook as CSV and merge data rows (deduped by article). */
    private function downloadAllTabs(string $url): array
    {
        if (! preg_match('#/spreadsheets/d/([a-zA-Z0-9_-]+)#', $url, $m)) {
            throw new \RuntimeException('Invalid Google Sheets URL.');
        }
        $id = $m[1];
        $gids = $this->fetchAllGids($id);
        if ($gids === []) {
            throw new \RuntimeException('Не удалось получить список вкладок (gid) книги.');
        }
        $this->line(sprintf('Tabs found: %d', count($gids)));

        $all = [];
        $seen = [];
        $tabsWithData = 0;
        foreach ($gids as $gid) {
            $csv = $this->fetchUrl("https://docs.google.com/spreadsheets/d/{$id}/export?format=csv&gid={$gid}");
            if ($csv === null || str_starts_with(ltrim($csv), '<')) {
                continue;
            }
            $rows = $this->normalise($this->csvToRows($csv));
            if ($rows !== []) {
                $tabsWithData++;
            }
            foreach ($rows as $item) {
                if (! isset($seen[$item['norm_article']])) {
                    $seen[$item['norm_article']] = true;
                    $all[] = $item;
                }
            }
        }
        $this->line(sprintf('Tabs with data: %d', $tabsWithData));

        // Hidden sheets are not listed in htmlview: read the 1C export by name.
        $csv = $this->fetchUrl("https://docs.google.com/spreadsheets/d/{$id}/gviz/tq?tqx=out:csv&sheet=".rawurlencode(self::FULL_EXPORT_SHEET));
        $extra = 0;
        if ($csv !== null && ! str_starts_with(ltrim($csv), '<')) {
            foreach ($this->normalise($this->csvToRows($csv)) as $item) {
                if (! isset($seen[$item['norm_article']])) {
                    $seen[$item['norm_article']] = true;
                    $all[] = $item;
                    $extra++;
                }
            }
        }
        $this->line(sprintf('Rows from the full export sheet: %d', $extra));

        return $all;
    }

    /** @return string[] unique gids from the workbook htmlview */
    private function fetchAllGids(string $id): array
    {
        $hv = $this->fetchUrl("https://docs.google.com/spreadsheets/d/{$id}/htmlview");
        if ($hv === null) {
            return [];
        }
        preg_match_all('/gid[=:]\s*"?(\d+)/', $hv, $m);

        return array_values(array_unique($m[1]));
    }

    private function fetchUrl(string $url): ?string
    {
        $ctx = stream_context_create([
            'http' => ['method' => 'GET', 'timeout' => 45, 'follow_location' => 1, 'max_redirects' => 10,
                'header' => "User-Agent: Mozilla/5.0 (compatible; KotlovBot/1.0)\r\nAccept: */*"],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $c = @file_get_contents($url, false, $ctx);

        return ($c === false || $c === '') ? null : $c;
    }

    /** @return array<int,array<int,string>> */
    private function csvToRows(string $csv): array
    {
        $head = substr($csv, 0, 16384);
        $delim = substr_count($head, ';') > substr_count($head, ',') ? ';' : ',';
        $rows = [];
        $h = fopen('php://temp', 'r+');
        fwrite($h, $csv);
        rewind($h);
        while (($r = fgetcsv($h, 0, $delim)) !== false) {
            $rows[] = array_map(fn ($v) => $this->clean((string) $v), $r);
        }
        fclose($h);

        return $rows;
    }

    // ── Parse local file (--stock-file) ───────────────────────────────────────────

    private function parseFile(string $path): array
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === 'csv') {
            return $this->normalise($this->csvToRows((string) file_get_contents($path)));
        }
        $sheet = IOFactory::load($path)->getActiveSheet();
        $raw = array_map(fn ($r) => array_map(fn ($v) => $this->clean((string) ($v ?? '')), $r),
            $sheet->toArray(null, true, true, false));

        return $this->normalise($raw);
    }

    private function normalise(array $raw): array
    {
        // Column layout varies per tab — «Одним листом» puts Опт1/МРЦ/Наличие at
        // 13/15/16, while category tabs («Циркуляционные» etc.) shift them to
        // 11/13/14 and add a second «Наличие». So detect columns from the tab's
        // own header row («Артикул» …); fall back to the fixed layout if absent.
        $c = self::COLS;
        $headerIdx = -1;
        foreach ($raw as $i => $row) {
            foreach ($row as $cell) {
                if (mb_strtolower(trim((string) $cell)) === 'артикул') {
                    $headerIdx = $i;
                    break 2;
                }
            }
        }
        if ($headerIdx >= 0) {
            $detected = $this->detectColumns($raw[$headerIdx]);
            if (isset($detected['article'], $detected['price'])) {
                $c = $detected + self::COLS; // detected wins; defaults fill any gap
            }
        }
        $this->detectedColumns = $c;

        $get = fn (array $row, string $key): string => isset($c[$key]) ? trim((string) ($row[$c[$key]] ?? '')) : '';

        $items = [];
        $seen = [];
        foreach ($raw as $i => $row) {
            if ($i <= $headerIdx) {
                continue; // skip everything up to and including the header
            }
            $article = $get($row, 'article');
            // Data row = article that contains a digit (numeric 61656 or alnum СС02428)
            // + a numeric Опт1 price. Skips title/section/brand-banner rows.
            if ($article === '' || mb_strtolower($article) === 'артикул' || ! preg_match('/\d/u', $article)) {
                continue;
            }
            $price = $this->num($get($row, 'price'));
            if ($price === null) {
                continue;
            }
            $norm = $this->normArticle($article);
            if (isset($seen[$norm])) {
                continue;
            }
            $seen[$norm] = true;

            $items[] = [
                'article' => $article,
                'norm_article' => $norm,
                'brand' => $get($row, 'brand'),
                'name' => $get($row, 'name'),
                'price' => $price,
                'retail_price' => $this->num($get($row, 'retail_price')),
                // The 1C export has a Minsk balance instead of a status text.
                'status_text' => $get($row, 'status') !== '' || ! isset($c['stock_qty'])
                    ? $get($row, 'status')
                    : (($this->num($get($row, 'stock_qty')) ?? 0) > 0 ? 'в наличии' : 'под заказ'),
            ];
        }

        return $items;
    }

    /** @var array<string,int> */
    private array $detectedColumns = [];

    private function detectColumns(array $header): array
    {
        $patterns = [
            'article' => ['артикул'],
            'brand' => ['бренд', 'производитель', 'марка'],
            'name' => ['модель', 'наименование', 'название', 'товар', 'номенклатура'],
            'price' => ['опт 1', 'опт1'],
            'retail_price' => ['мрц', 'ррц', 'рекомендуем', 'розниц'],
            'status' => ['наличие'],
            'stock_qty' => ['остаток в минске'],
        ];
        $candidates = [];
        foreach ($header as $idx => $cell) {
            $low = mb_strtolower(trim($cell));
            if ($low === '') {
                continue;
            }
            foreach ($patterns as $key => $kws) {
                foreach ($kws as $prio => $kw) {
                    if ($low === $kw || str_starts_with($low, $kw)) {
                        if (! isset($candidates[$key]) || $prio < $candidates[$key][0]) {
                            $candidates[$key] = [$prio, $idx];
                        }
                        break;
                    }
                }
            }
        }
        $map = [];
        foreach ($candidates as $k => [, $idx]) {
            $map[$k] = $idx;
        }

        return $map;
    }

    private function col(array $row, array $map, string $key): string
    {
        return isset($map[$key]) ? trim((string) ($row[$map[$key]] ?? '')) : '';
    }

    // ── Stock ───────────────────────────────────────────────────────────────────

    /** @return array{status:string,in_stock:bool,delivery_days:?int} */
    private function stock(string $text): array
    {
        $t = mb_strtolower(trim($text));
        if ($t === '') {
            return ['status' => 'unknown', 'in_stock' => false, 'delivery_days' => null];
        }
        // «ожидается» is an incoming delivery: sold as «под заказ».
        if (str_contains($t, 'заказ') || str_contains($t, 'ожида')) {
            return ['status' => 'preorder', 'in_stock' => false,
                'delivery_days' => str_contains($t, 'мес') ? 60 : (str_contains($t, 'нед') ? 10 : 14)];
        }
        if (str_contains($t, 'нет') || str_contains($t, 'отсут') || str_contains($t, 'снят')) {
            return ['status' => 'out_of_stock', 'in_stock' => false, 'delivery_days' => null];
        }
        if (str_contains($t, 'налич') || str_contains($t, 'склад') || str_contains($t, 'есть')) {
            return ['status' => 'in_stock', 'in_stock' => true, 'delivery_days' => 0];
        }

        return ['status' => 'unknown', 'in_stock' => false, 'delivery_days' => null];
    }

    // ── Index & matching ──────────────────────────────────────────────────────────

    private function buildIndex(): void
    {
        // A command object can run twice in one process (tests, Artisan::call): start clean.
        $this->brandById = $this->brandByName = $this->indexBySupplierArticle = $this->indexBySku = [];
        $this->indexByBrandModel = $this->modelCollisions = $this->nameById = $this->staleArticles = [];
        $this->supplyById = [];
        $this->supplierId = 0;
        $this->offerLinks = null;
        DB::table('brands')->get(['id', 'name'])->each(function ($b) {
            $this->brandById[(int) $b->id] = $b->name;
            $this->brandByName[mb_strtolower($b->name)] = (int) $b->id;
        });

        $sid = $this->supplierId();
        if ($sid > 0) {
            DB::table('supplier_products')->where('supplier_id', $sid)->whereNotNull('product_id')
                ->get(['supplier_article', 'product_id'])
                ->each(fn ($sp) => $this->indexBySupplierArticle[$this->normArticle($sp->supplier_article)] = (int) $sp->product_id);
        }
        foreach (self::MANUAL_LINKS as $article => $productId) {
            if (DB::table('products')->where('id', $productId)->where('is_archived', false)->exists()) {
                $this->indexBySupplierArticle[$this->normArticle((string) $article)] = $productId;
            }
        }

        DB::table('products')->where('is_archived', false)->select(['id', 'sku', 'name', 'brand_id', 'specs'])
            ->chunkById(500, function ($products) {
                $products->each(function ($p) {
                    $this->nameById[(int) $p->id] = (string) $p->name;
                    $this->supplyById[(int) $p->id] = $this->supplyClasses($p->name.' '.json_encode(json_decode($p->specs ?? '[]', true), JSON_UNESCAPED_UNICODE));
                    $this->indexBySku[mb_strtoupper(trim((string) $p->sku))] = (int) $p->id;
                    // Cards without a brand still name it in the title («Насосная станция UNIPUMP AUTO QB 80»).
                    // A brand_id pointing at a deleted brand counts as no brand.
                    $bid = isset($this->brandById[(int) $p->brand_id]) ? (int) $p->brand_id : (int) $this->brandInName((string) $p->name);
                    if ($bid > 0) {
                        $model = $this->model((string) $p->name, $this->brandById[$bid] ?? '');
                        if ($model !== '') {
                            $current = $this->indexByBrandModel[$bid][$model] ?? null;
                            // Two cards with the same model key: link neither rather than a wrong one.
                            $this->indexByBrandModel[$bid][$model] = $current === null || $current === (int) $p->id ? (int) $p->id : 0;
                            $this->modelCollisions[$bid][$model][] = (int) $p->id;
                        }
                    }
                });
            });
    }

    /** Why a card is (not) linked: its index entry and the price rows naming the same numbers. */
    private function trace(array $rows): void
    {
        $linked = DB::table('supplier_products')->where('supplier_id', $this->supplierId());
        foreach (DB::table('products')->whereIn('id', array_map('intval', (array) $this->option('trace')))->get(['id', 'name', 'brand_id', 'is_archived', 'price', 'requires_price_confirmation', 'manual_stock_management', 'in_stock', 'stock_qty']) as $p) {
            // Public retail and stock only: never print purchase prices or export credentials.
            $this->line(sprintf('audit.tsk_sync.trace=%d:public_retail_cents:%d:price_hold:%d:manual_stock:%d:in_stock:%d:quantity:%d',
                $p->id, (int) round((float) $p->price * 100), (int) $p->requires_price_confirmation,
                (int) $p->manual_stock_management, (int) $p->in_stock, (int) $p->stock_qty));
            $bid = isset($this->brandById[(int) $p->brand_id]) ? (int) $p->brand_id : (int) $this->brandInName((string) $p->name);
            $key = $this->model((string) $p->name, $this->brandById[$bid] ?? '');
            preg_match_all('/\d+/', $key, $m);
            $digits = implode(' ', $m[0]);
            if (preg_match('/\(([^)]*)\)/u', (string) $p->name, $paren)) {
                $this->line('audit.tsk_sync.trace='.$p->id.':hex:'.bin2hex($paren[1]));
            }
            $this->line(sprintf('audit.tsk_sync.trace=%d:%d:%d:%d:%s:%s', $p->id, (int) $p->is_archived, $bid, (int) ($this->indexByBrandModel[$bid][$key] ?? -1),
                (clone $linked)->where('product_id', $p->id)->pluck('supplier_article')->implode(',') ?: '-', Str::ascii($key)));
            foreach ($rows as $row) {
                $rowKey = $this->model($row['name'], $this->brandById[(int) $row['resolved_brand_id']] ?? '');
                preg_match_all('/\d+/', $rowKey, $rm);
                if ($digits !== '' && implode(' ', $rm[0]) === $digits && (int) $row['resolved_brand_id'] === $bid) {
                    $this->line(sprintf('audit.tsk_sync.trace=%d:offer:%s:retail_cents:%d:in_stock:%d',
                        $p->id, $row['norm_article'], (int) round((float) ($row['retail_price'] ?? 0) * 100), (int) $row['stock']['in_stock']));
                    $this->line(sprintf('audit.tsk_sync.trace_row=%d:%s:%d:%s:%s', $p->id, $row['norm_article'], (int) ($row['matched_product_id'] ?? 0), $row['confidence'] ?? 'none', Str::ascii($rowKey)));
                }
            }
        }
    }

    private function classify(array $row): array
    {
        $brandId = $this->resolveBrand($row['brand']);
        $stock = $row['export_stock'] ?? $this->stock($row['status_text']);
        $match = $this->match($row, $brandId);
        $catId = $this->resolveCategory($row['name']);

        $action = match (true) {
            $match !== null => 'matched',
            trim($row['brand']) === '' => 'brand_missing', // only when no brand text at all
            $stock['status'] === 'out_of_stock' => 'skipped_out_of_stock',
            $this->option('in-stock-only') && $stock['status'] !== 'in_stock' => 'skipped_not_in_stock',
            default => 'create_candidate', // brand auto-created at apply if new
        };

        return $row + [
            'matched_product_id' => $match['product_id'] ?? null,
            'matched_sku' => $match['sku'] ?? null,
            'confidence' => $match['confidence'] ?? null,
            'resolved_brand_id' => $brandId,
            'resolved_category_id' => $catId,
            'stock' => $stock,
            'action' => $action,
        ];
    }

    private function match(array $row, ?int $brandId): ?array
    {
        if (isset($this->indexBySupplierArticle[$row['norm_article']])) {
            $pid = $this->indexBySupplierArticle[$row['norm_article']];
            if ($this->namesAnotherModel($row['name'], $this->nameById[$pid] ?? '') || $this->voltageConflict($row['name'], $pid)) {
                // An old link points at the neighbouring model (RV-80N row on the RV-100N card): match afresh.
                $this->staleArticles[$row['norm_article']] = $pid;
                $this->line("audit.tsk_sync.conflict={$pid}:{$row['norm_article']}");
            } else {
                $this->reportDuplicate($pid, $row, $brandId);

                return ['product_id' => $pid, 'sku' => $this->sku($pid), 'confidence' => 'exact_supplier_article'];
            }
        }
        $up = mb_strtoupper($row['norm_article']);
        if (isset($this->indexBySku[$up])) {
            if ($this->voltageConflict($row['name'], $this->indexBySku[$up])) {
                return null;
            }

            return ['product_id' => $this->indexBySku[$up], 'sku' => $up, 'confidence' => 'exact_sku'];
        }
        if ($brandId !== null && ! empty($this->indexByBrandModel[$brandId])) {
            $model = $this->model($row['name'], $this->brandById[$brandId] ?? '');
            if ($model !== '' && ! empty($this->indexByBrandModel[$brandId][$model])) {
                $pid = $this->indexByBrandModel[$brandId][$model];
                if ($this->voltageConflict($row['name'], $pid)) {
                    return null;
                }

                return ['product_id' => $pid, 'sku' => $this->sku($pid), 'confidence' => 'brand_model'];
            }
            if ($model !== '' && count($this->modelCollisions[$brandId][$model] ?? []) > 1) {
                $this->line('audit.tsk_sync.collision='.implode(',', $this->modelCollisions[$brandId][$model]));
            }
        }

        return null;
    }

    /** Explicitly different supply ranges are different executions, even with the same model numbers. */
    private function voltageConflict(string $name, int $productId): bool
    {
        $row = $this->supplyClasses($name);
        $card = $this->supplyById[$productId] ?? [];

        return $row !== [] && $card !== [] && array_intersect($row, $card) === [];
    }

    private function supplyClasses(string $text): array
    {
        preg_match_all('/(?<!\d)(220|230|240|380|400|415)\s*(?:V|В)(?![\p{L}])/iu', $text, $matches);

        return array_unique(array_map(fn ($value) => (int) $value < 300 ? '220-240' : '380-415', $matches[1]));
    }

    /**
     * The card has a number the row lacks AND the row has one the card lacks:
     * «CP 25-40 130» on «CP 25-40 180». Extra row numbers alone (power «0,37 кВт»,
     * «370 Вт») are fine.
     */
    private function namesAnotherModel(string $rowName, string $cardName): bool
    {
        $numbers = function (string $name): array {
            $name = preg_replace('/\d{8,}/', ' ', $name) ?? $name;
            preg_match_all('/\d+(?:[.,]\d+)?(?!\d|[.,]\d|\s*(?:квт|вт|в|л|бар|мм|м|kw|w|v|гц|hz|об)(?![\p{L}]))/iu', $name, $m);

            return array_unique(array_map(fn (string $n): string => ltrim(str_replace(',', '.', $n), '0') ?: '0', $m[0]));
        };
        $row = $numbers($rowName);
        $card = $numbers($cardName);

        return $cardName !== '' && $row !== [] && array_diff($row, $card) !== [] && array_diff($card, $row) !== [];
    }

    /** A linked row whose model also names another card: that card is a duplicate. */
    private function reportDuplicate(int $linkedId, array $row, ?int $brandId): void
    {
        $model = $brandId !== null ? $this->model($row['name'], $this->brandById[$brandId] ?? '') : '';
        foreach ($model !== '' ? $this->modelCollisions[$brandId][$model] ?? [] : [] as $otherId) {
            if ($otherId !== $linkedId) {
                $this->line("audit.tsk_sync.duplicate={$linkedId},{$otherId}");
            }
        }
    }

    private function resolveBrand(string $name): ?int
    {
        $key = mb_strtolower(trim($name));
        if ($key === '') {
            return null;
        }
        if (isset($this->brandByName[$key])) {
            return $this->brandByName[$key];
        }
        foreach ($this->brandByName as $n => $id) {
            if (str_starts_with($key, $n) || str_starts_with($n, $key)) {
                return $id;
            }
        }

        return null;
    }

    private function findOrCreateBrand(string $name): int
    {
        $name = trim($name);
        $existing = DB::table('brands')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id');
        if ($existing) {
            return (int) $existing;
        }

        return (int) DB::table('brands')->insertGetId([
            'name' => $name, 'slug' => Str::slug($name) ?: Str::random(8),
            'h1' => $name, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function resolveCategory(string $name): int
    {
        $slug = TskPumpClassifier::categorySlug($name) ?? 'vodosnabzhenie';

        if (! array_key_exists($slug, $this->categoryIdBySlug)) {
            $this->categoryIdBySlug[$slug] = (int) (DB::table('categories')
                ->where('slug', $slug)
                ->value('id') ?? self::CATEGORY_FALLBACKS[$slug] ?? self::CATEGORY_FALLBACKS['vodosnabzhenie']);
        }

        return $this->categoryIdBySlug[$slug];
    }

    // ── Dry-run report (step 12) ──────────────────────────────────────────────────

    private function showDryRun(array $rows): int
    {
        $this->newLine();
        $this->info('Найденные колонки: '.implode(', ', array_keys($this->detectedColumns)));

        $statuses = [];
        $actions = [];
        foreach ($rows as $r) {
            $statuses[$r['stock']['status']] = ($statuses[$r['stock']['status']] ?? 0) + 1;
            $actions[$r['action']] = ($actions[$r['action']] ?? 0) + 1;
        }
        $live = ($actions['matched'] ?? 0) + ($actions['create_candidate'] ?? 0);
        $skipped = count($rows) - $live;

        $this->table(['метрика', 'кол-во'], [
            ['строк (данные)', count($rows)],
            ['живых (matched + create)', $live],
            ['пропущено (brand/cat/out/dup)', $skipped],
        ]);
        $this->info('Статусы наличия:');
        $this->table(['stock_status', 'кол-во'], array_map(fn ($k, $v) => [$k, $v], array_keys($statuses), array_values($statuses)));
        $this->info('Действия:');
        $this->table(['action', 'кол-во'], array_map(fn ($k, $v) => [$k, $v], array_keys($actions), array_values($actions)));

        // ── Покрытие брендов: что из прайса уже есть в каталоге ───────────────────
        $brands = [];
        foreach ($rows as $r) {
            $b = trim($r['brand']);
            if ($b === '') {
                continue;
            }
            $brands[$b]['rows'] = ($brands[$b]['rows'] ?? 0) + 1;
            $brands[$b]['resolved'] = $r['resolved_brand_id'] !== null;
        }
        ksort($brands);
        $this->newLine();
        $this->info('Бренды прайса (есть ли в каталоге):');
        $this->table(['бренд', 'строк', 'в каталоге?'],
            array_map(fn ($b, $i) => [$b, $i['rows'], $i['resolved'] ? 'да' : '<fg=yellow>НЕТ</>'], array_keys($brands), $brands));

        // ── Что уже есть локально в целевых категориях насосов ────────────────────
        $catNames = DB::table('categories')->whereIn('id', [272, 60, 251, 265])->pluck('name', 'id');
        $existing = DB::table('products')->where('is_archived', false)
            ->whereIn('category_id', [272, 60, 251, 265])
            ->select('category_id', DB::raw('count(*) as c'))->groupBy('category_id')->pluck('c', 'category_id');
        $this->info('Существующие активные товары в категориях насосов (с чем будем склеивать):');
        $this->table(['cat_id', 'категория', 'товаров в каталоге'],
            collect([272, 60, 251, 265])->map(fn ($c) => [$c, $catNames[$c] ?? '—', $existing[$c] ?? 0])->all());

        // ── Уверенность матчинга (как именно склеилось) ───────────────────────────
        $conf = [];
        foreach ($rows as $r) {
            if ($r['action'] === 'matched') {
                $conf[$r['confidence']] = ($conf[$r['confidence']] ?? 0) + 1;
            }
        }
        if ($conf !== []) {
            $this->info('Матчинг по уверенности:');
            $this->table(['confidence', 'кол-во'], array_map(fn ($k, $v) => [$k, $v], array_keys($conf), array_values($conf)));
        }

        $this->info('Примеры (10):');
        $this->table(
            ['article', 'brand', 'name', 'опт1', 'мрц', 'статус', 'in_stock', 'action', 'matched_sku'],
            array_map(fn ($r) => [
                mb_substr($r['article'], 0, 14), mb_substr($r['brand'], 0, 12), mb_substr($r['name'], 0, 30),
                number_format($r['price'], 2), $r['retail_price'] !== null ? number_format($r['retail_price'], 2) : '—',
                $r['stock']['status'], $r['stock']['in_stock'] ? 'да' : 'нет', $r['action'], $r['matched_sku'] ?? '—',
            ], array_slice($rows, 0, 10))
        );

        $this->compareWithStoredLinks($rows);

        $this->newLine();
        $this->line('Запусти с <fg=green>--apply</> (и <fg=green>--create-new</> для новых).');
        $this->line('metric.tsk_sync.rows='.count($rows));
        $this->line('metric.tsk_sync.matched='.($actions['matched'] ?? 0));
        $this->line('metric.tsk_sync.create_candidates='.($actions['create_candidate'] ?? 0));
        $this->line('metric.tsk_sync.skipped='.$skipped);
        if ($this->option('create-new')) {
            $creatable = array_filter($rows, fn (array $r): bool => $r['action'] === 'create_candidate' && $r['resolved_category_id'] !== null && $this->mayCreate($r));
            $this->line('metric.tsk_sync.would_create='.count($creatable));
            foreach (array_count_values(array_map(fn (array $r): int => (int) $r['resolved_category_id'], $creatable)) as $category => $count) {
                $this->line("audit.tsk_sync.would_create_category={$category}:{$count}");
            }
            foreach (array_count_values(array_map(fn (array $r): string => Str::slug($r['brand']) ?: 'none', $creatable)) as $brand => $count) {
                $this->line("audit.tsk_sync.would_create_brand={$brand}:{$count}");
            }
        }

        return self::SUCCESS;
    }

    // ── Apply ───────────────────────────────────────────────────────────────────

    private function applyChanges(array $rows, bool $createNew, ?int $categoryId = null): int
    {
        $now = now();
        $sid = $this->ensureSupplier($now);
        $syncId = $this->ensureSync($now);
        $stats = array_fill_keys([
            'matched', 'created', 'updated', 'brand_missing', 'category_missing', 'skipped', 'errors',
            'errors_supplier_link', 'errors_product_update', 'errors_duplicate', 'errors_data', 'stale_links_detached', 'offers_stored',
        ], 0);
        $touchedProductIds = [];

        foreach ($rows as $r) {
            if (in_array($r['action'], ['brand_missing', 'category_missing'], true)) {
                $stats[$r['action']]++;

                continue;
            }
            if (($r['action'] === 'skipped_out_of_stock' || $r['action'] === 'skipped_not_in_stock')
                && ! isset($this->staleArticles[$r['norm_article']])) {
                $stats['skipped']++;

                continue;
            }
            $stage = 'supplier_link';
            try {
                if ($r['matched_product_id'] !== null) {
                    $pid = (int) $r['matched_product_id'];
                    $this->upsertSupplierProduct($r, $pid, (string) $r['matched_sku'], $sid, $syncId, $now);
                    $touchedProductIds[] = $pid;
                    $stats['matched']++;
                    $stage = 'product_update';
                    if ($this->updateProductRetailAndStock($r, $pid, $now)) {
                        $stats['updated']++;
                    }
                } elseif ($createNew && trim($r['brand']) !== '' && $r['resolved_category_id'] !== null && $this->mayCreate($r)) {
                    $r['resolved_brand_id'] = $r['resolved_brand_id'] ?? $this->findOrCreateBrand($r['brand']);
                    $pid = $this->createProduct($r, $now);
                    $sku = $this->sku($pid);
                    $this->upsertSupplierProduct($r, $pid, $sku, $sid, $syncId, $now);
                    $touchedProductIds[] = $pid;
                    $stats['created']++;
                    $this->line("[create] {$r['article']} → {$sku}");
                } else {
                    if (isset($this->staleArticles[$r['norm_article']])) {
                        // No card for this model: drop the wrong link instead of keeping the neighbour's price.
                        DB::table('supplier_products')->where('supplier_id', $sid)
                            ->where('product_id', $this->staleArticles[$r['norm_article']])
                            ->where(fn ($query) => $query->where('supplier_article_normalized', $r['norm_article'])
                                ->orWhere('supplier_article', $r['norm_article']))
                            ->update(['product_id' => null, 'product_sku' => null, 'match_status' => 'unmatched', 'updated_at' => $now]);
                        $touchedProductIds[] = $this->staleArticles[$r['norm_article']];
                        $stats['stale_links_detached']++;
                        $this->offerLinks = null;
                    }
                    if ($this->storeOffer($r, $sid, $syncId, $now)) {
                        $stats['offers_stored']++;
                    }
                    $stats['skipped']++;
                }
            } catch (\Throwable $e) {
                $stats['errors']++;
                $stats['errors_'.$stage]++;
                $sqlState = $e instanceof QueryException
                    ? (string) ($e->errorInfo[0] ?? '')
                    : '';
                if ($sqlState === '23000') {
                    $stats['errors_duplicate']++;
                } elseif (str_starts_with($sqlState, '22')) {
                    $stats['errors_data']++;
                }
                $this->warn("[error] {$r['article']}: ".$e->getMessage());
            }
        }

        // Mark supplier links absent for products no longer in the price (do NOT delete).
        $present = array_filter(array_map(fn ($r) => $r['norm_article'], $rows));
        $touchedProductIds = array_merge($touchedProductIds, $this->deactivateMissing($sid, $present, $now, $categoryId));
        app(SupplierProductAvailabilityService::class)->refreshMany($touchedProductIds, $now);

        $this->newLine();
        $this->table(['метрика', 'кол-во'], array_map(fn ($k, $v) => [$k, $v], array_keys($stats), array_values($stats)));
        foreach ($stats as $name => $value) {
            $this->line("metric.tsk_sync.{$name}={$value}");
        }

        return $stats['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function updateProductRetailAndStock(array $row, int $productId, $now): bool
    {
        return DB::transaction(function () use ($row, $productId, $now): bool {
            $product = DB::table('products')->where('id', $productId)->lockForUpdate()->first([
                'price',
                'in_stock',
                'availability_status',
                'requires_price_confirmation', 'manual_stock_management', 'onec_retail_byn', 'is_sale', 'currency',
            ]);
            if (! $product) {
                return false;
            }

            $update = [
                'in_stock' => $row['stock']['in_stock'],
                'availability_status' => $this->productAvailability($row['stock']['status']),
                'updated_at' => $now,
            ];
            if ($row['retail_price'] !== null) {
                $update['price'] = $row['retail_price'];
            }
            $hold = $this->exportPriceHold($row, $product);
            $holdChanged = $hold !== null && $hold !== (bool) $product->requires_price_confirmation;
            if ($hold !== null) {
                $update['requires_price_confirmation'] = $hold;
            }

            $changed = (bool) $product->in_stock !== (bool) $update['in_stock']
                || (string) $product->availability_status !== (string) $update['availability_status']
                || (isset($update['price']) && abs((float) $product->price - (float) $update['price']) > 0.001)
                || $holdChanged;

            if ($changed) {
                DB::table('products')->where('id', $productId)->update($update);
            }
            if ($holdChanged) {
                ActivityLog::create([
                    'action' => $hold ? 'tsk_export_price_hold_applied' : 'tsk_export_price_hold_released',
                    'model_type' => Product::class, 'model_id' => $productId,
                    'old_values' => ['requires_price_confirmation' => (bool) $product->requires_price_confirmation],
                    'new_values' => ['requires_price_confirmation' => $hold, 'public_retail' => $row['retail_price'],
                        'supplier_article' => $row['norm_article']],
                    'user_agent' => 'supplier:sync-tsk-nasosy',
                ]);
            }

            return $changed;
        });
    }

    /** A validated cabinet export owns retail; never publish its purchase price as retail. */
    private function exportPriceHold(array $row, object $product): ?bool
    {
        if (($row['source'] ?? null) !== 'tsk_export' || ($row['retail_price'] ?? 0) <= 0 || ($row['price'] ?? 0) <= 0
            || $product->manual_stock_management || (float) $product->onec_retail_byn > 0 || $product->is_sale
            || ! in_array($product->currency, [null, '', 'BYN'], true)) {
            return null;
        }

        return (($row['retail_price'] - $row['price']) / $row['retail_price'] * 100)
            < (float) config('shop.order_management.minimum_margin_percent', 10);
    }

    /** Full matched catalogue audit, including unchanged prices hidden by an old hold. */
    private function auditPriceVisibility(array $rows): void
    {
        $byProduct = collect($rows)->filter(fn ($row) => $row['action'] === 'matched')->keyBy('matched_product_id');
        $metrics = ['visibility_checked' => 0, 'visibility_retail_changed' => 0, 'visibility_releases' => 0,
            'visibility_holds' => 0, 'visibility_protected' => 0];
        foreach ($byProduct->keys()->chunk(500) as $ids) {
            foreach (DB::table('products')->whereIn('id', $ids)->get(['id', 'price', 'requires_price_confirmation',
                'manual_stock_management', 'onec_retail_byn', 'is_sale', 'currency']) as $product) {
                $row = $byProduct[$product->id];
                $metrics['visibility_checked']++;
                $metrics['visibility_retail_changed'] += (int) ($row['retail_price'] !== null && abs((float) $product->price - $row['retail_price']) > 0.005);
                $hold = $this->exportPriceHold($row, $product);
                $reason = match (true) {
                    $hold === false && (bool) $product->requires_price_confirmation => 'release',
                    $hold === true && ! $product->requires_price_confirmation => 'hold',
                    $hold === null && (bool) $product->requires_price_confirmation => 'protected',
                    default => null,
                };
                if ($reason !== null) {
                    $key = ['release' => 'visibility_releases', 'hold' => 'visibility_holds', 'protected' => 'visibility_protected'][$reason];
                    $metrics[$key]++;
                    $this->line('audit.tsk_sync.price_visibility='.$product->id.':'.$reason);
                }
            }
        }
        foreach ($metrics as $key => $value) {
            $this->line("metric.tsk_sync.{$key}={$value}");
        }
    }

    private function productAvailability(string $stockStatus): string
    {
        return match ($stockStatus) {
            'in_stock' => 'in_stock',
            'out_of_stock' => 'out_of_stock',
            default => 'check',
        };
    }

    /** Supplier price row as a supplier_products record; $pid 0 = no card yet (an offer a manager can turn into one). */
    private function offerPayload(array $r, int $pid, string $sku, ?int $syncId, $now): array
    {
        return [
            'supplier_article' => $r['norm_article'],
            'supplier_article_normalized' => $r['norm_article'],
            'supplier_sync_id' => $syncId,
            'product_id' => $pid ?: null,
            'product_sku' => $pid ? $sku : null,
            'supplier_name' => Str::limit(trim($r['brand'].' '.$r['name']), 255, ''),
            'source_url' => self::SOURCE_URL,
            'price' => $r['price'],          // Опт1 — закупка
            'currency' => 'BYN',
            'currency_rate' => 1.0,
            'price_byn' => $r['price'],
            'in_stock' => $r['stock']['in_stock'],
            'stock_status' => $r['stock']['status'],
            'stock_text' => $r['status_text'] !== '' ? $r['status_text'] : null,
            'delivery_days' => $r['stock']['delivery_days'],
            'match_status' => $pid ? 'matched' : 'unmatched',
            'match_confidence' => $pid ? $r['confidence'] : null,
            'raw' => json_encode(['article' => $r['article'], 'brand' => $r['brand'], 'retail' => $r['retail_price']]
                + array_filter(['source' => $r['source'] ?? null, 'lead_time' => $r['lead_time'] ?? null, 'barcode' => $r['barcode'] ?? null]), JSON_UNESCAPED_UNICODE),
            'last_synced_at' => $now,
            'last_stock_synced_at' => $now,
            'updated_at' => $now,
        ]
            // The export gives free Minsk stock (capped at 10, pumps at 5); the sheet gives none.
            + (array_key_exists('stock_qty', $r) ? ['stock_quantity' => $r['stock_qty']] : []);
    }

    /**
     * Keep a price row without a card as an unlinked offer: a manager writing a
     * КП finds it and creates the card (SupplierOfferCardCreator).
     */
    private function storeOffer(array $r, int $sid, ?int $syncId, $now): bool
    {
        if ((float) ($r['price'] ?? 0) <= 0) {
            return false;
        }
        $this->offerLinks ??= DB::table('supplier_products')->where('supplier_id', $sid)->pluck('product_id', 'supplier_article')->all();
        if (! array_key_exists($r['norm_article'], $this->offerLinks)) {
            DB::table('supplier_products')->insert($this->offerPayload($r, 0, '', $syncId, $now) + ['supplier_id' => $sid, 'created_at' => $now]);
            $this->offerLinks[$r['norm_article']] = null;

            return true;
        }
        if ($this->offerLinks[$r['norm_article']] !== null) {
            return false;
        }
        DB::table('supplier_products')->where('supplier_id', $sid)->where('supplier_article', $r['norm_article'])
            ->update($this->offerPayload($r, 0, '', $syncId, $now));

        return true;
    }

    private function upsertSupplierProduct(array $r, int $pid, string $sku, int $sid, ?int $syncId, $now): void
    {
        $payload = $this->offerPayload($r, $pid, $sku, $syncId, $now);

        // The supplier article is the unique external identity. Prefer its row
        // before a product-level fallback; otherwise changing an older product
        // link to an article that already exists can violate the supplier/article
        // unique index.
        $existing = DB::table('supplier_products')
            ->where('supplier_id', $sid)
            ->where('supplier_article', $r['norm_article'])
            ->value('id');
        $existing ??= DB::table('supplier_products')
            ->where('supplier_id', $sid)
            ->where('product_id', $pid)
            ->value('id');
        if ($existing) {
            DB::table('supplier_products')->where('id', $existing)->update($payload);

            return;
        }
        DB::table('supplier_products')->updateOrInsert(
            ['supplier_id' => $sid, 'supplier_article' => $r['norm_article']],
            $payload + ['created_at' => $now]
        );
    }

    private ?array $aqualiderArticles = null;

    private function mayCreate(array $r): bool
    {
        // A new card needs a real category: motors, pool pumps and other rows the
        // classifier does not know stay out instead of landing in a generic one.
        if (TskPumpClassifier::categorySlug((string) $r['name']) === null) {
            return false;
        }
        $brand = trim((string) $this->option('create-brand'));
        if ($brand !== '' && mb_strtolower(trim($r['brand'])) !== mb_strtolower($brand)) {
            return false;
        }
        $excluded = array_filter(array_map(fn (string $b): string => mb_strtolower(trim($b)), explode(',', (string) $this->option('create-exclude-brands'))));
        if (in_array(mb_strtolower(trim($r['brand'])), $excluded, true)) {
            return false;
        }
        $categories = array_filter(array_map('trim', explode(',', (string) $this->option('create-categories'))));
        if ($categories !== [] && ! in_array(TskPumpClassifier::categorySlug((string) $r['name']), $categories, true)) {
            return false;
        }
        if (! $this->option('create-with-aqualider')) {
            return true;
        }
        if ($this->aqualiderArticles === null) {
            // aqualider.by card URLs end with the ТСК article: /p/…-wellmix-wrs-d-50-120sf-17109972
            $xml = (string) Http::timeout(60)->retry(3, 2000, throw: false)->get('https://aqualider.by/sitemap.xml')->body();
            preg_match_all('#<loc>https://aqualider\.by/p/[^<]*-(\d{4,})</loc>#', $xml, $m);
            $this->aqualiderArticles = array_flip(array_map(fn (string $a): string => ltrim($a, '0'), $m[1]));
        }

        return isset($this->aqualiderArticles[ltrim((string) $r['norm_article'], '0')]);
    }

    private function createProduct(array $r, $now): int
    {
        $brand = $this->brandById[(int) $r['resolved_brand_id']] ?? '';
        // «Циркуляционный насос Wellmix WRS …» already names the brand.
        $name = mb_stripos($r['name'], trim($r['brand'])) !== false ? trim($r['name']) : trim($r['brand'].' '.$r['name']);
        $name = $name !== '' ? $name : $r['article'];

        return (int) DB::table('products')->insertGetId([
            'category_id' => (int) $r['resolved_category_id'],
            'brand_id' => (int) $r['resolved_brand_id'],
            'name' => $name,
            'h1' => $name,
            'sku' => $this->nextSku(),
            'slug' => $this->uniqueSlug($name),
            'price' => $r['retail_price'] ?? 0,   // retail (МРЦ); markup logic handled by project rules
            'currency' => 'BYN',
            'images' => json_encode([]),
            'specs' => json_encode([]),
            'unit' => 'шт',
            'is_active' => true,
            'is_archived' => false,
            'in_stock' => $r['stock']['in_stock'],
            'stock_qty' => null,
            'is_new' => true,
            'meta_title' => $name.' купить в %city%',
            'meta_description' => $name.' — купить по выгодной цене в Беларуси.',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @return array<int, int> */
    private function deactivateMissing(int $sid, array $presentArticles, $now, ?int $categoryId = null): array
    {
        $present = array_values(array_unique($presentArticles));
        $query = DB::table('supplier_products')
            ->where('supplier_id', $sid)
            ->when($categoryId !== null, fn ($q) => $q->whereIn(
                'product_id',
                DB::table('products')->select('id')->where('category_id', $categoryId)
            ))
            ->when($present !== [], fn ($q) => $q->whereNotIn('supplier_article', $present));
        $productIds = $query->clone()->whereNotNull('product_id')->pluck('product_id')->map(fn ($id) => (int) $id)->all();
        $query->update(['in_stock' => false, 'stock_status' => 'out_of_stock', 'updated_at' => $now]);

        return $productIds;
    }

    // ── Supplier / sync registration ──────────────────────────────────────────────

    private function ensureSupplier($now): int
    {
        $existing = DB::table('suppliers')->where('code', self::SUPPLIER_CODE)->first();
        if ($existing) {
            DB::table('suppliers')->where('id', $existing->id)->update([
                'name' => self::SUPPLIER_NAME, 'is_active' => true, 'updated_at' => $now,
            ]);

            return (int) $existing->id;
        }

        return (int) DB::table('suppliers')->insertGetId([
            'code' => self::SUPPLIER_CODE, 'name' => self::SUPPLIER_NAME, 'currency' => 'BYN',
            'currency_rate' => 1, 'contact' => self::SOURCE_URL,
            'notes' => 'Насосное оборудование (aqualider.by). Опт 1 = закупка. «Под заказ» = preorder.',
            'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function ensureSync($now): ?int
    {
        if (! Schema::hasTable('supplier_syncs')) {
            return null;
        }
        DB::table('supplier_syncs')->updateOrInsert(
            ['key' => self::SYNC_KEY],
            ['name' => self::SUPPLIER_NAME, 'code' => self::SUPPLIER_CODE, 'title' => 'ТСК Насосы: цены и наличие',
                'description' => $this->source === 'export'
                   ? 'Цены/наличие из выгрузки кабинета tsk-nasosy.by: ваша цена = закупка, МРЦ = розница, остаток Минска.'
                   : 'Цены/наличие из Google Sheets. Опт 1 = закупка; «под заказ» = preorder.',
                'command' => 'supplier:sync-tsk-nasosy', 'source_url' => self::SOURCE_URL,
                'image_disk_path' => 'img/products/tsk-nasosy', 'is_active' => true,
                'last_run_at' => $now, 'updated_at' => $now, 'created_at' => $now]
        );

        return (int) DB::table('supplier_syncs')->where('key', self::SYNC_KEY)->value('id');
    }

    private function supplierId(): int
    {
        // Not cached while the supplier does not exist yet (ensureSupplier creates it later in the run).
        return $this->supplierId ?: $this->supplierId = (int) (DB::table('suppliers')->where('code', self::SUPPLIER_CODE)->value('id') ?? 0);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────────

    private function sku(int $pid): string
    {
        return (string) DB::table('products')->where('id', $pid)->value('sku');
    }

    private function nextSku(): string
    {
        $max = DB::table('products')->where('sku', 'like', 'KOTLOV-%')->pluck('sku')
            ->map(fn ($s) => preg_match('/^KOTLOV-(\d+)$/', (string) $s, $m) ? (int) $m[1] : 0)->max() ?? 0;
        $next = max(0, (int) $max) + 1;
        do {
            $sku = sprintf('KOTLOV-%06d', $next++);
        } while (DB::table('products')->where('sku', $sku)->exists());

        return $sku;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'tsk-nasos';
        $slug = $base;
        $i = 2;
        while (DB::table('products')->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }

    private function normArticle(string $s): string
    {
        $s = mb_strtoupper(trim($s));
        // Fold Cyrillic look-alikes to Latin so «СС02428» (sheet) == «CC02428» (site).
        $s = strtr($s, ['А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'У' => 'Y', 'Х' => 'X']);

        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    /** Category words to drop so «Насос Unipump CP 32-60 180» == «CP 32-60 180». */
    /** Owner-approved links the model key cannot make: ТСК article => product id. */
    private const MANUAL_LINKS = [
        // «LPA 25-40 180»: card 5890 «LPA 25-40» is a shorter duplicate of 8472; keep the row on 8472.
        '24834' => 8472,
    ];

    private const MODEL_STOPWORDS = [
        'НАСОС', 'НАСОСНЫЙ', 'НАСОСНАЯ', 'ЦИРКУЛЯЦИОННЫЙ', 'ЦИРКУЛЯЦИОННАЯ',
        'СКВАЖИННЫЙ', 'ДРЕНАЖНЫЙ', 'ДРЕНАЖНО', 'ФЕКАЛЬНЫЙ', 'ПОВЕРХНОСТНЫЙ',
        'ПОГРУЖНОЙ', 'ВИХРЕВОЙ', 'САМОВСАСЫВАЮЩИЙ', 'СТАНЦИЯ', 'КОМПЛЕКТ',
        'АВТ', 'АВТОМАТИЧЕСКАЯ', 'АВТОМАТИЧЕСКОГО', 'ВОДОСНАБЖЕНИЯ', 'АДАПТ', 'АДАПТИВНАЯ',
        'УНИВЕРСАЛЬНАЯ', 'МНОГОСТУПЕНЧАТЫЙ', 'КОНСОЛЬНЫЙ', 'ЦЕНТРОБЕЖНЫЙ', 'ЦЕНТРОБЕЖНЫИ',
    ];

    private const HOMOGLYPHS = [
        'А' => 'A', 'В' => 'B', 'С' => 'C', 'Е' => 'E', 'Н' => 'H', 'К' => 'K',
        'М' => 'M', 'О' => 'O', 'Р' => 'P', 'Т' => 'T', 'Х' => 'X',
    ];

    /**
     * Order-free model key: «Насос поверхностный UNIPUMP QB-80» == «Поверхностный
     * вихревой насос QB 80», «(г/а 2 л)» == «(г/а 2л)», «QB 80-5» == «QB 80 - 5».
     * Numbers stay separate tokens, so «QB 80» ≠ «AUTO QB 80» ≠ «AUTO QB 80-5»,
     * and «JET 100 S» ≠ «JET 100 S-S».
     */
    private function model(string $productName, string $brand): string
    {
        $n = mb_strtoupper($productName);
        if ($brand !== '') {
            $n = preg_replace('/'.preg_quote(mb_strtoupper($brand), '/').'/u', ' ', $n) ?? $n;
        }
        // «(г/а 2л)» and «(р/а 2 л)» both name the tank; only its volume tells models apart.
        $n = preg_replace('~(?<![А-ЯЁA-Z])[ГРPR][^\p{L}\p{N}]{1,3}[АA](?![А-ЯЁA-Z])~u', ' ', $n) ?? $n;
        // «UPС 25-40» / «МН 200 А» typed in Cyrillic: fold look-alike letters of model codes
        // (words with any Latin letter, or made of look-alike letters only).
        $n = preg_replace_callback('/[A-ZА-ЯЁ]+/u', fn ($m) => preg_match('/[A-Z]/', $m[0]) || preg_match('/^[АВСЕНКМОРТХ]+$/u', $m[0])
            ? strtr($m[0], self::HOMOGLYPHS) : $m[0], $n) ?? $n;
        $n = preg_replace('/(?<=\d)(?=[А-ЯЁA-Z])|(?<=[А-ЯЁA-Z])(?=\d)/u', ' ', $n) ?? $n;
        $n = preg_replace('/[^А-ЯЁA-Z0-9]+/u', ' ', $n) ?? $n;
        // Repeated tokens stay: «AUTO JET 100 S-S» is another model than «AUTO JET 100 S».
        $toks = array_filter(
            preg_split('/\s+/u', trim($n)) ?: [],
            fn ($t) => $t !== '' && ! in_array($t, self::MODEL_STOPWORDS, true)
                && ! in_array($t, array_map(fn ($w) => strtr($w, self::HOMOGLYPHS), self::MODEL_STOPWORDS), true)
        );
        if (! preg_grep('/\d/', $toks)) {
            return '';
        }
        sort($toks, SORT_STRING);

        return implode(' ', $toks);
    }

    /** Brand id of the first catalogue brand named as a whole word in the title. */
    private function brandInName(string $name): ?int
    {
        foreach (preg_split('/[^\p{L}\p{N}-]+/u', mb_strtolower($name)) ?: [] as $word) {
            if (mb_strlen($word) >= 4 && isset($this->brandByName[$word])) {
                return $this->brandByName[$word];
            }
        }

        return null;
    }

    private function num(string $v): ?float
    {
        if (trim($v) === '') {
            return null;
        }
        $clean = str_replace([' ', "\u{A0}", ','], ['', '', '.'], $v);
        if (! preg_match('/-?\d+(?:\.\d+)?/', $clean, $m)) {
            return null;
        }

        return (float) $m[0];
    }

    private function clean(string $v): string
    {
        $v = html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $v = str_replace("\u{A0}", ' ', $v);

        return trim(preg_replace('/\s+/u', ' ', $v) ?? $v);
    }
}
