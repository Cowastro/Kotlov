<?php

namespace App\Console\Commands;

use App\Services\ProductSourceEnricher;
use App\Services\SupplierProductAvailabilityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SyncMaitekGroupCommand extends Command
{
    protected $signature = 'supplier:sync-maitek-group
        {--dry-run : Preview only}
        {--apply : Write supplier prices, stock and optional products}
        {--sheet-url= : Google Sheets URL}
        {--gid=* : Process only selected Google Sheet gid values}
        {--brand=* : Process only selected brands, repeatable or comma-separated}
        {--all-brands : Read every brand of the price (review of brands not synced yet)}
        {--available-only : Keep only rows with positive stock}
        {--create-new : Create products that do not match existing catalog items}
        {--create-new-teny : Create hidden cards (until a photo is added) for new heating elements of the price}
        {--enrich-created : Parse source_url after product creation}
        {--sync-retail-prices : Update products.price from retail BYN}
        {--candidate-report= : Write create_candidate review CSV to a path}
        {--limit= : Process only N parsed rows after filters}
        {--offset=0 : Skip N parsed rows after filters}';

    protected $description = 'Audit and sync Maitek Group Google price list: STEN, Karakan, Greolit prices, stock and source URLs.';

    private const SUPPLIER_CODE = 'maitek-group';
    private const SUPPLIER_NAME = 'Майтек Групп';
    private const SYNC_KEY = 'maitek_group_price';
    private const SOURCE_URL = 'https://docs.google.com/spreadsheets/d/1Cucw7U8f2Qs6U7kcWZvrdwZitXgP17j5W0TcujUFiN8/edit';
    private const DEFAULT_SHEET_URL = 'https://docs.google.com/spreadsheets/d/1Cucw7U8f2Qs6U7kcWZvrdwZitXgP17j5W0TcujUFiN8/edit?pli=1&gid=1879571452#gid=1879571452';

    private const DEFAULT_BRANDS = ['СТЭН', 'КАРАКАН', 'GREOLIT', 'FERROLI', 'HOTEX', 'SKAT', 'Сангай', 'INNOWARM'];

    /** The «ТЭНы» tab: its prices and stock are kept one to one with Maitek (the owner's rule). */
    private const TENY_GID = '1999481119';

    private const TENY_NAME_PATTERN = '/(^|[^а-яё])(тэн|тнбр|тэнб|анод|термостат стержнев)/iu';

    /** Brands whose missing models are not created from this price (their category cannot be told from the row). */
    private const NO_CREATE_BRANDS = ['ferroli'];

    /** @var array<string,int> */
    private array $brandByKey = [];

    /** @var array<int,string> */
    private array $brandNameById = [];

    /** @var array<string,int> */
    private array $indexBySupplierArticle = [];

    /** @var array<string,int> */
    private array $indexByBrandName = [];

    /** @var array<string,int> */
    private array $indexByProductName = [];

    /** @var array<string,int> */
    private array $indexByModelSignature = [];

    /** @var array<string,int> */
    private array $indexBySourceUrl = [];

    /** @var array<string,int> */
    private array $categoryBySlug = [];

    /** @var array<string,int> other suppliers' compact articles (factory codes) => card */
    private array $indexByForeignArticle = [];

    /** @var array<string,int> brand_id|latin model («vitabelhf32») => card */
    private array $indexByLatinModel = [];

    /** @var array<int,float> cheapest positive cost of the other suppliers of a card */
    private array $otherCostByProduct = [];

    /** @var array<int,true> cards linked to a supplier other than Maitek */
    private array $sharedProductIds = [];

    /** @var array<string,int> how many price rows point at each source page */
    private array $sourceUrlRows = [];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply') && ! (bool) $this->option('dry-run');
        $createNew = (bool) $this->option('create-new');

        $this->line($apply
            ? '<fg=red;options=bold>APPLY: Maitek Group sync will write changes.</>'
            : '<fg=yellow;options=bold>DRY RUN: Maitek Group sync will preview only.</>');

        try {
            $rows = $this->loadRows($this->option('sheet-url') ?: self::DEFAULT_SHEET_URL);
        } catch (\Throwable $e) {
            $this->error('Google Sheet load failed: ' . $e->getMessage());
            return self::FAILURE;
        }

        $brandFilter = $this->brandFilter();
        $rows = array_values(array_filter($rows, function (array $row) use ($brandFilter) {
            if ($row['name'] === '' || ($row['price_byn'] === null && $row['retail_byn'] === null)) {
                return false;
            }

            $brandKey = $this->brandKey($row['brand']);
            if (! (bool) $this->option('all-brands') && ! isset($brandFilter[$brandKey])) {
                return false;
            }

            if ((bool) $this->option('available-only') && ! $row['in_stock']) {
                return false;
            }

            return true;
        }));

        $offset = max(0, (int) $this->option('offset'));
        if ($offset > 0) {
            $rows = array_slice($rows, $offset);
        }

        $limit = $this->option('limit');
        if ($limit !== null && (int) $limit > 0) {
            $rows = array_slice($rows, 0, (int) $limit);
        }

        $this->buildIndexes();
        foreach ($rows as $row) {
            $sourceKey = $this->sourceKey((string) $row['source_url']);
            if ($sourceKey !== '') {
                $this->sourceUrlRows[$sourceKey] = ($this->sourceUrlRows[$sourceKey] ?? 0) + 1;
            }
        }
        $classified = array_map(fn (array $row) => $this->classify($row), $rows);
        $this->printMetrics($classified);

        return $apply
            ? $this->applyRows($classified, $createNew)
            : $this->report($classified);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function loadRows(string $sheetUrl): array
    {
        $sheetId = $this->sheetId($sheetUrl);
        $gids = $this->selectedGids($sheetId);
        $this->info(sprintf('Google Sheet gids: %d', count($gids)));

        $rows = [];
        $seen = [];
        $seenNames = [];
        $flatRows = [];

        foreach ($gids as $gid) {
            $csv = $this->fetch("https://docs.google.com/spreadsheets/d/{$sheetId}/export?format=csv&gid={$gid}");
            if ($csv === null || trim($csv) === '' || str_starts_with(ltrim($csv), '<')) {
                continue;
            }

            $csvRows = $this->csvRows($csv);
            if ($this->isFlatExportSheet($csvRows[0] ?? [])) {
                // Read last, only for what no other tab has (SKAT has no tab of its own).
                $flatRows[$gid] = $csvRows;
                continue;
            }
            $hasCodeColumn = $this->hasCodeColumn($csvRows);

            $linksByRow = $this->loadLinksByRow($sheetId, $gid);
            $section = '';
            foreach ($csvRows as $rowIndex => $cells) {
                $sheetRow = $rowIndex + 1;
                $title = $this->sectionTitle($cells);
                if ($title !== null) {
                    $section = $title;
                    continue;
                }
                $item = $this->normaliseRow($cells, $gid, $sheetRow, $linksByRow[$sheetRow] ?? null, $hasCodeColumn);
                if ($item === null) {
                    continue;
                }
                $item['section'] = $section;

                $nameKey = $this->nameKey($item['brand'] . ' ' . $item['name']);
                $dedupe = $item['norm_article'] ?: $nameKey;
                if ($dedupe !== '' && isset($seen[$dedupe]) && $seen[$dedupe] !== $nameKey) {
                    // Sizes of one family share a source page (G 1¼ / G 1½): tell them apart by name.
                    $item['supplier_article'] = $item['brand'] . ' ' . $item['name'];
                    $item['norm_article'] = $this->normArticle($item['supplier_article']);
                    $dedupe = $item['norm_article'];
                }
                if ($dedupe === '' || isset($seen[$dedupe])) {
                    continue;
                }

                $seen[$dedupe] = $nameKey;
                $seenNames[$nameKey] = true;
                $rows[] = $item;
            }
        }

        foreach ($flatRows as $gid => $csvRows) {
            foreach (array_slice($csvRows, 1, null, true) as $rowIndex => $cells) {
                // Лист | Раздел | Модель | ОПТ BYN | РРЦ BYN | Кол-во | Гарантия | Бренд | Страна | Описание
                $item = $this->normaliseRow(
                    ['', $cells[2] ?? '', '', '', $cells[3] ?? '', $cells[4] ?? '', $cells[5] ?? '', $cells[6] ?? '', $cells[7] ?? '', $cells[8] ?? '', $cells[9] ?? ''],
                    (string) $gid, $rowIndex + 1, null,
                );
                if ($item === null) {
                    continue;
                }
                $nameKey = $this->nameKey($item['brand'] . ' ' . $item['name']);
                if (isset($seenNames[$nameKey]) || isset($seen[$item['norm_article']])) {
                    continue;
                }
                $item['section'] = $this->clean($cells[1] ?? '');
                $seen[$item['norm_article']] = $nameKey;
                $seenNames[$nameKey] = true;
                $rows[] = $item;
            }
        }

        return $rows;
    }

    /**
     * A section heading row («Электрические котлы HOTEX BE …»): text in A or B and no BYN price.
     *
     * @param  array<int,string>  $cells
     */
    private function sectionTitle(array $cells): ?string
    {
        $title = $this->firstNonEmpty($cells[0] ?? '', $cells[1] ?? '');
        if ($title === '' || $this->money($cells[4] ?? '') !== null || $this->money($cells[5] ?? '') !== null) {
            return null;
        }
        $low = mb_strtolower($title);
        if (str_contains($low, 'отдел продаж') || str_contains($low, 'модель')) {
            return null;
        }

        return $title;
    }

    /**
     * Ferroli-style sheets: «Модель | Код / артикул | …» — column B holds the factory code, not the name.
     *
     * @param  array<int,array<int,string>>  $rows
     */
    private function hasCodeColumn(array $rows): bool
    {
        foreach (array_slice($rows, 0, 8) as $cells) {
            if (str_starts_with(mb_strtolower(trim((string) ($cells[1] ?? ''))), 'код')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The «Выгрузка» tab repeats every sheet as one table headed «Лист, Раздел, Модель…».
     *
     * @param  array<int,string>  $header
     */
    private function isFlatExportSheet(array $header): bool
    {
        return mb_strtolower(trim((string) ($header[0] ?? ''))) === 'лист'
            && mb_strtolower(trim((string) ($header[1] ?? ''))) === 'раздел';
    }

    private function sheetId(string $url): string
    {
        if (! preg_match('#/spreadsheets/d/([a-zA-Z0-9_-]+)#', $url, $match)) {
            throw new \RuntimeException('Invalid Google Sheets URL.');
        }

        return $match[1];
    }

    /**
     * @return string[]
     */
    private function selectedGids(string $sheetId): array
    {
        $selected = $this->csvOption('gid');
        if ($selected !== []) {
            return $selected;
        }

        $html = $this->fetch("https://docs.google.com/spreadsheets/d/{$sheetId}/htmlview");
        if ($html === null) {
            throw new \RuntimeException('Unable to load Google Sheet htmlview.');
        }

        preg_match_all('/gid[=:]\\\\?"?(\d+)/', $html, $matches);
        $gids = array_values(array_unique($matches[1] ?? []));
        sort($gids, SORT_NUMERIC);

        if ($gids === []) {
            throw new \RuntimeException('No sheet gids found.');
        }

        return $gids;
    }

    /**
     * @return array<int,string>
     */
    private function loadLinksByRow(string $sheetId, string $gid): array
    {
        $html = $this->fetch("https://docs.google.com/spreadsheets/d/{$sheetId}/htmlview/sheet?headers=true&gid={$gid}");
        if ($html === null) {
            return [];
        }

        $links = [];
        preg_match_all('/<tr\b[^>]*>(.*?)<\/tr>/is', $html, $rows);
        foreach ($rows[1] ?? [] as $tr) {
            if (! preg_match('/<th\b[^>]*class="row-headers-background"[^>]*>.*?<div\b[^>]*>(\d+)<\/div>/is', $tr, $rowMatch)) {
                continue;
            }

            if (! preg_match('/<a\b[^>]*href="([^"]+)"/i', $tr, $linkMatch)) {
                continue;
            }

            $url = html_entity_decode($linkMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $links[(int) $rowMatch[1]] = $this->unwrapGoogleUrl($url);
        }

        return $links;
    }

    private function unwrapGoogleUrl(string $url): string
    {
        $parts = parse_url($url);
        if (($parts['host'] ?? '') === 'www.google.com' && isset($parts['query'])) {
            parse_str($parts['query'], $query);
            if (! empty($query['q']) && is_string($query['q'])) {
                return $query['q'];
            }
        }

        return $url;
    }

    /**
     * @return array<int,array<int,string>>
     */
    private function csvRows(string $csv): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csv);
        rewind($handle);

        $rows = [];
        while (($row = fgetcsv($handle, 0, ',')) !== false) {
            $rows[] = array_map(fn ($value) => $this->clean((string) $value), $row);
        }

        fclose($handle);

        return $rows;
    }

    /**
     * @param array<int,string> $cells
     * @return array<string,mixed>|null
     */
    private function normaliseRow(array $cells, string $gid, int $sheetRow, ?string $sourceUrl, bool $hasCodeColumn = false): ?array
    {
        $code = $hasCodeColumn ? $this->clean($cells[1] ?? '') : '';
        $name = $hasCodeColumn ? $this->clean($cells[0] ?? '') : $this->firstNonEmpty($cells[1] ?? '', $cells[0] ?? '');
        if ($name === '' || $this->isHeaderLike($name)) {
            return null;
        }

        $brand = $this->resolveBrandText($cells[8] ?? '', $name);
        if ($brand === '') {
            return null;
        }

        // Columns C/D hold another currency (USD on HOTEX, EUR on Ferroli): only E/F are BYN.
        $price = $this->money($cells[4] ?? '');
        $retail = $this->money($cells[5] ?? '');
        if ($price !== null && $retail !== null && $retail < $price) {
            $retail = null;
        }
        $stockText = $this->clean($cells[6] ?? '');
        $stockQuantity = $this->stockQuantity($stockText);
        $article = $code !== '' ? $code : $this->supplierArticle($brand, $name, $sourceUrl);
        $sourceUrl = $sourceUrl ?: $this->greolitSourceUrl($brand, $name) ?: $this->innowarmSourceUrl($brand, $name);

        return [
            'gid' => $gid,
            'sheet_row' => $sheetRow,
            'name' => $name,
            'brand' => $brand,
            'country' => $this->clean($cells[9] ?? ''),
            'short_description' => $this->clean($cells[10] ?? ''),
            'warranty' => $this->clean($cells[7] ?? ''),
            'price_byn' => $price,
            'retail_byn' => $retail,
            'stock_text' => $stockText,
            'stock_quantity' => $stockQuantity,
            'in_stock' => $this->inStock($stockText, $stockQuantity),
            'source_url' => $sourceUrl,
            'supplier_article' => $article,
            'norm_article' => $this->normArticle($article),
        ];
    }

    private function isHeaderLike(string $value): bool
    {
        $low = mb_strtolower($value);

        return str_contains($low, 'модель')
            || str_contains($low, 'характеристика')
            || str_contains($low, 'отдел продаж')
            || str_contains($low, 'сервисный центр')
            || in_array($low, ['каракан', 'стэн', 'greolit', 'греолит'], true);
    }

    private function resolveBrandText(string $rawBrand, string $name): string
    {
        $text = mb_strtolower($rawBrand . ' ' . $name);

        if (str_contains($text, 'greolit') || str_contains($text, 'греолит')) {
            return 'Greolit';
        }

        if (str_contains($text, 'каракан')) {
            return 'Каракан';
        }

        if (str_contains($text, 'стэн') || str_contains($text, 'sten')) {
            return 'СТЭН';
        }

        $raw = mb_strtolower(trim($rawBrand));
        if (in_array($raw, ['innowrm', 'innowarm'], true)) {
            return 'INNOWARM';
        }

        if ($raw === 'skat') {
            return 'SKAT';
        }

        return trim($rawBrand);
    }

    private function supplierArticle(string $brand, string $name, ?string $sourceUrl): string
    {
        if ($this->brandKey($brand) === 'greolit') {
            return $brand . ' ' . $name;
        }

        if ($sourceUrl) {
            $path = trim((string) parse_url($sourceUrl, PHP_URL_PATH), '/');
            $slug = basename($path);
            if ($slug !== '') {
                return $slug;
            }
        }

        return $brand . ' ' . $name;
    }

    /** The maker's page of an INNOWARM towel-rail heater (HP003, HP015…): one page per series, all colours and powers. */
    private function innowarmSourceUrl(string $brand, string $name): ?string
    {
        if ($brand !== 'INNOWARM' || preg_match('/^\s*(HP0\d\d)/i', $name, $match) !== 1) {
            return null;
        }

        $slug = match (strtoupper($match[1])) {
            'HP007', 'HP008' => 'hp007-hp008',
            'HP017' => 'hp017-mira',
            default => strtolower($match[1]),
        };

        return 'https://innowarm.com/wordpress/index.php/product/' . $slug . '/';
    }

    private function greolitSourceUrl(string $brand, string $name): ?string
    {
        if ($this->brandKey($brand) !== 'greolit') {
            return null;
        }

        $key = $this->nameKey($name);

        if (str_contains($key, 'street')) {
            return 'https://greolit.by/product/tverdotoplivnyj-kotel-street-naruzhnogo-primenenija/';
        }

        if (str_contains($key, 'heatair')) {
            return 'https://greolit.by/product/tverdotoplivnyj-kotel-greolit-heatair-pellet/';
        }

        if (str_contains($key, 'titan')) {
            return 'https://greolit.by/product/tverdotoplivnyj-kotel-titan-pellet/';
        }

        if (str_contains($key, 'gazogenerator') || str_contains($key, 'gazogeneratorom')) {
            return 'https://greolit.by/product/tverdotoplivnyj-kotel-na-shhepe-opilkah-s-gazogeneratorom/';
        }

        if (str_contains($key, 'shhepe') || str_contains($key, 'opilkah')) {
            return 'https://greolit.by/product/tverdotoplivnyj-kotel-profi-na-shhepe-opilkah/';
        }

        if (str_contains($key, 'profi pellet universal')) {
            return 'https://greolit.by/product/tverdotoplivnyj-kotel-profi-pellet-universalnyj/';
        }

        if (str_contains($key, 'profi pellet')) {
            return 'https://greolit.by/product/tverdotoplivnyj-kotel-profi-pellet-50-250-kvt/';
        }

        if (str_contains($key, 'profi')) {
            return 'https://greolit.by/product/tverdotoplivnyj-kotel-profi-50-250-kvt/';
        }

        if (str_contains($key, 'deep')) {
            return 'https://greolit.by/product/tverdotoplivnyj-kotel-deep-plus-20-40-kvt/';
        }

        return null;
    }

    private function money(string $value): ?float
    {
        $value = trim(str_replace(["\xc2\xa0", ' '], '', $value));
        if ($value === '' || ! preg_match('/\d/', $value)) {
            return null;
        }

        $value = preg_replace('/[^\d,.\-]/u', '', $value) ?? '';
        if (str_contains($value, ',') && str_contains($value, '.')) {
            $value = str_replace(',', '', $value);
        } else {
            $value = str_replace(',', '.', $value);
        }

        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    private function stockQuantity(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (preg_match('/>\s*(\d+)/u', $value, $match)) {
            return (int) $match[1] + 1;
        }

        if (preg_match('/^\d+$/', $value)) {
            return (int) $value;
        }

        return null;
    }

    private function inStock(string $text, ?int $quantity): bool
    {
        if ($quantity !== null) {
            return $quantity > 0;
        }

        $low = mb_strtolower($text);

        return str_contains($low, 'налич') || str_contains($low, 'склад') || str_contains($low, 'есть');
    }

    private function buildIndexes(): void
    {
        DB::table('brands')->get(['id', 'name'])->each(function ($brand) {
            $this->brandByKey[$this->brandKey((string) $brand->name)] = (int) $brand->id;
            $this->brandNameById[(int) $brand->id] = (string) $brand->name;
        });

        DB::table('categories')->get(['id', 'slug'])->each(function ($category) {
            $this->categoryBySlug[(string) $category->slug] = (int) $category->id;
        });

        $supplierId = $this->supplierId();
        if ($supplierId > 0) {
            DB::table('supplier_products')
                ->where('supplier_id', $supplierId)
                ->whereNotNull('product_id')
                ->get(['supplier_article_normalized', 'supplier_article', 'source_url', 'product_id'])
                ->each(function ($row) {
                    $productId = (int) $row->product_id;
                    foreach ([$row->supplier_article_normalized, $row->supplier_article] as $article) {
                        $key = $this->normArticle((string) $article);
                        if ($key !== '') {
                            $this->indexBySupplierArticle[$key] = $productId;
                        }
                    }

                    $sourceKey = $this->sourceKey((string) $row->source_url);
                    if ($sourceKey !== '') {
                        $this->indexBySourceUrl[$sourceKey] = $productId;
                    }
                });
        }

        DB::table('supplier_products')
            ->where('supplier_id', '!=', $supplierId)
            ->whereNotNull('product_id')
            ->get(['supplier_article', 'product_id', 'price_byn'])
            ->each(function ($row) {
                $this->sharedProductIds[(int) $row->product_id] = true;
                if ((float) $row->price_byn > 0) {
                    $current = $this->otherCostByProduct[(int) $row->product_id] ?? null;
                    $this->otherCostByProduct[(int) $row->product_id] = $current === null ? (float) $row->price_byn : min($current, (float) $row->price_byn);
                }
                $key = $this->factoryCode((string) $row->supplier_article);
                if ($key !== '') {
                    $this->indexByForeignArticle[$key] ??= (int) $row->product_id;
                }
            });

        // Cards linked to a supplier go last, so of duplicate cards the supplied one wins the latin-model key.
        DB::table('products')
            ->where('is_archived', false)
            ->get(['id', 'name', 'brand_id'])
            ->sortBy(fn ($product) => [isset($this->sharedProductIds[(int) $product->id]) ? 1 : 0, -(int) $product->id])
            ->each(function ($product) {
                $brandId = (int) $product->brand_id;
                $latin = $brandId > 0 && isset($this->brandNameById[$brandId]) ? $this->latinModel((string) $product->name, $this->brandNameById[$brandId]) : '';
                if ($latin !== '') {
                    $this->indexByLatinModel[$brandId . '|' . $latin] = (int) $product->id;
                }
            });

        DB::table('products')
            ->where('is_archived', false)
            ->get(['id', 'name', 'brand_id'])
            ->each(function ($product) {
                $productId = (int) $product->id;
                $nameKey = $this->nameKey((string) $product->name);
                if ($nameKey !== '') {
                    $this->indexByProductName[$nameKey] = $productId;
                }

                $signature = $this->modelSignature((string) $product->name);
                if ($signature !== '') {
                    $this->indexByModelSignature[$signature] = $productId;
                }

                $brandId = (int) $product->brand_id;
                if ($brandId > 0 && isset($this->brandNameById[$brandId])) {
                    $key = $this->brandKey($this->brandNameById[$brandId]) . '|' . $this->modelKey((string) $product->name, $this->brandNameById[$brandId]);
                    $this->indexByBrandName[$key] = $productId;
                }
            });
    }

    /**
     * @return array<string,mixed>
     */
    private function classify(array $row): array
    {
        $brandId = $this->brandByKey[$this->brandKey($row['brand'])] ?? null;
        $match = $this->match($row, $brandId);
        $categoryId = $this->categoryId($row);

        $action = match (true) {
            $match !== null => 'matched',
            $categoryId === null => 'category_missing',
            default => 'create_candidate',
        };

        return $row + [
            'brand_id' => $brandId,
            'category_id' => $categoryId,
            'matched_product_id' => $match['product_id'] ?? null,
            'match_confidence' => $match['confidence'] ?? null,
            'action' => $action,
        ];
    }

    private function match(array $row, ?int $brandId): ?array
    {
        if (isset($this->indexBySupplierArticle[$row['norm_article']])) {
            return ['product_id' => $this->indexBySupplierArticle[$row['norm_article']], 'confidence' => 'supplier_article'];
        }

        $code = $this->factoryCode((string) $row['supplier_article']);
        if ($code !== '' && isset($this->indexByForeignArticle[$code])) {
            return ['product_id' => $this->indexByForeignArticle[$code], 'confidence' => 'factory_code'];
        }

        $sourceKey = $this->sourceKey((string) $row['source_url']);
        // One page often covers several versions (с автоматикой / без): only a page unique to this row identifies it.
        if ($sourceKey !== '' && ($this->sourceUrlRows[$sourceKey] ?? 0) <= 1 && isset($this->indexBySourceUrl[$sourceKey])) {
            return ['product_id' => $this->indexBySourceUrl[$sourceKey], 'confidence' => 'source_url'];
        }

        $nameKey = $this->nameKey($row['brand'] . ' ' . $row['name']);
        if (isset($this->indexByProductName[$nameKey])) {
            return ['product_id' => $this->indexByProductName[$nameKey], 'confidence' => 'exact_name'];
        }

        $plainNameKey = $this->nameKey($row['name']);
        if (isset($this->indexByProductName[$plainNameKey])) {
            return ['product_id' => $this->indexByProductName[$plainNameKey], 'confidence' => 'exact_plain_name'];
        }

        $signature = $this->modelSignature($row['brand'] . ' ' . $row['name']);
        if ($signature !== '' && isset($this->indexByModelSignature[$signature])) {
            return ['product_id' => $this->indexByModelSignature[$signature], 'confidence' => 'model_signature'];
        }

        $plainSignature = $this->modelSignature($row['name']);
        if ($plainSignature !== '' && isset($this->indexByModelSignature[$plainSignature])) {
            return ['product_id' => $this->indexByModelSignature[$plainSignature], 'confidence' => 'plain_model_signature'];
        }

        if ($brandId !== null) {
            $latin = $this->latinModel($row['name'], $this->brandNameById[$brandId] ?? $row['brand']);
            if ($latin !== '' && isset($this->indexByLatinModel[$brandId . '|' . $latin])) {
                return ['product_id' => $this->indexByLatinModel[$brandId . '|' . $latin], 'confidence' => 'latin_model'];
            }
        }

        if ($brandId !== null) {
            $brand = $this->brandNameById[$brandId] ?? $row['brand'];
            $modelKey = $this->brandKey($brand) . '|' . $this->modelKey($row['name'], $brand);
            if (isset($this->indexByBrandName[$modelKey])) {
                return ['product_id' => $this->indexByBrandName[$modelKey], 'confidence' => 'brand_model'];
            }
        }

        return null;
    }

    private function categoryId(array $row): ?int
    {
        $name = mb_strtolower($row['name'] . ' ' . $row['short_description']);

        // The section heading first: a model's long description mentions valves and adapters too.
        // Within an electric boiler section only the boilers themselves are electric boilers.
        $section = mb_strtolower((string) ($row['section'] ?? ''));
        if (preg_match('/клапан|регулятор|анод|термостат/u', mb_strtolower($row['name'])) !== 1
            && preg_match('/электрические котлы|(?:^|[^\pL])эвпм/u', $section) === 1) {
            return $this->categoryBySlug['elektricheskie'] ?? null;
        }

        if (str_contains($name, 'дымоход')) {
            return $this->categoryBySlug['dymohody'] ?? $this->categoryBySlug['prochie-dymohod'] ?? null;
        }

        if (str_contains($name, 'клапан') || str_contains($name, 'заглуш') || str_contains($name, 'переходник')) {
            return $this->categoryBySlug['komplektuyushhie-dlya-otopleniya'] ?? null;
        }

        // Control units of electric boilers (ПУЭ, ПЭУ) and the electric boiler lines (ЭВПМ, Стандарт, Эко, 220/380 В),
        // judged by the title alone: a ТЭН description also talks about boilers and 220 V.
        $title = mb_strtolower($row['name']);
        if (preg_match('/(?:^|[^\\pL])(?:пуэ|пэу)-/u', $title) === 1) {
            return $this->categoryBySlug['elektricheskie'] ?? null;
        }

        if (preg_match('/котел|котёл/u', $title) === 1 && preg_match('/эвпм|стандарт|(?:^|[^\\pL])эко(?:[^\\pL]|$)|220|380/u', $title) === 1) {
            return $this->categoryBySlug['elektricheskie'] ?? null;
        }

        if (preg_match('/(?:^|[^\\pL])(?:тэн|тнбр)/u', $name) === 1) {
            return $this->categoryBySlug['elektricheskie-teny-dlya-otopleniya'] ?? null;
        }

        if (str_contains($name, 'электр')) {
            return $this->categoryBySlug['elektricheskie'] ?? null;
        }

        if (str_contains($name, 'печь')) {
            return $this->categoryBySlug['pechi'] ?? $this->categoryBySlug['pechki'] ?? null;
        }

        if (str_contains($name, 'котел') || str_contains($name, 'котёл') || str_contains($name, 'каракан') || str_contains($name, 'стэн')) {
            return $this->categoryBySlug['tverdotoplivnye'] ?? $this->categoryBySlug['kotly'] ?? null;
        }

        return $this->categoryBySlug['komplektuyushhie-dlya-otopleniya'] ?? null;
    }

    /**
     * ASCII-only metric/audit lines for the GitHub Actions log: what the price holds now
     * and how the stored supplier links compare to it.
     *
     * @param  array<int,array<string,mixed>>  $rows
     */
    private function printMetrics(array $rows): void
    {
        $this->line('metric.maitek.rows=' . count($rows));
        $this->line('metric.maitek.rows_in_stock=' . count(array_filter($rows, fn ($row) => $row['in_stock'])));
        foreach ($this->counts($rows, 'action') as [$action, $count]) {
            $this->line('metric.maitek.action_' . Str::slug((string) $action, '_') . '=' . $count);
        }
        foreach ($this->counts($rows, 'brand') as [$brand, $count]) {
            $this->line('metric.maitek.brand_' . Str::slug((string) $brand, '_') . '=' . $count);
        }
        foreach ($rows as $row) {
            if ($row['action'] === 'matched') {
                $this->line(sprintf('audit.maitek.matched=%s:%d:%d:%s:%s', $row['gid'], $row['sheet_row'], $row['matched_product_id'], Str::slug((string) $row['match_confidence']), Str::slug(Str::limit((string) $row['name'], 60, ''))));
            } else {
                $this->line(sprintf('audit.maitek.unmatched=%s:%d:%s:%s:%d:%s',
                    $row['gid'], $row['sheet_row'], Str::slug((string) $row['brand']), Str::slug(Str::limit((string) $row['name'], 60, '')), $row['in_stock'] ? 1 : 0,
                    $row['category_id'] ? (string) array_search($row['category_id'], $this->categoryBySlug, true) : 'none'));
            }
        }

        $matchedTimes = array_count_values(array_filter(array_map(fn ($row) => (int) ($row['matched_product_id'] ?? 0), $rows)));
        $this->line('metric.maitek.products_matched_twice=' . count(array_filter($matchedTimes, fn ($times) => $times > 1)));
        foreach (array_keys(array_filter($matchedTimes, fn ($times) => $times > 1)) as $productId) {
            $this->line(sprintf('audit.maitek.twice=%d:%s', $productId, (string) DB::table('products')->where('id', $productId)->value('slug')));
        }

        $this->printOverlap($rows);
        $this->line('metric.maitek.reseller_rows=' . count(array_filter($rows, fn ($row) => (int) ($row['matched_product_id'] ?? 0) > 0 && $this->isResold($row, (int) $row['matched_product_id']))));

        $supplierId = $this->supplierId();
        $this->line('metric.maitek.supplier_exists=' . ($supplierId > 0 ? 1 : 0));
        if ($supplierId <= 0) {
            return;
        }

        $links = DB::table('supplier_products')->where('supplier_id', $supplierId);
        $this->line('metric.maitek.links_total=' . (clone $links)->count());
        $this->line('metric.maitek.links_with_product=' . (clone $links)->whereNotNull('product_id')->count());
        $this->line('metric.maitek.links_in_stock=' . (clone $links)->where('in_stock', true)->count());
        $this->line('metric.maitek.links_synced_36h=' . (clone $links)->where('last_synced_at', '>=', now()->subHours(36))->count());
        $this->line('metric.maitek.links_stale_7d=' . (clone $links)->where(fn ($q) => $q->whereNull('last_synced_at')->orWhere('last_synced_at', '<', now()->subDays(7)))->count());
        $last = (clone $links)->max('last_synced_at');
        $this->line('metric.maitek.last_sync_age_hours=' . ($last ? (int) abs(now()->diffInHours($last)) : 99999));

        $matchedIds = array_flip(array_filter(array_map(fn ($row) => (int) ($row['matched_product_id'] ?? 0), $rows)));
        $linked = (clone $links)->whereNotNull('product_id')->get(['product_id', 'in_stock']);
        $missing = $linked->filter(fn ($link) => ! isset($matchedIds[(int) $link->product_id]));
        $this->line('metric.maitek.links_missing_from_price=' . $missing->count());
        $this->line('metric.maitek.links_missing_from_price_in_stock=' . $missing->where('in_stock', true)->count());
        $products = DB::table('products')->whereIn('id', $linked->pluck('product_id'))->get(['id', 'slug', 'is_active', 'price']);
        $this->line('metric.maitek.products_active=' . $products->where('is_active', true)->count());
        foreach ($missing as $link) {
            $product = $products->firstWhere('id', (int) $link->product_id);
            $this->line(sprintf('audit.maitek.missing=%d:%s:%d', $link->product_id, (string) ($product->slug ?? 'none'), $link->in_stock ? 1 : 0));
        }
    }

    /**
     * For price rows that found a card: which other suppliers already carry that card and at what cost,
     * so a brand is taken from Maitek only where they are the better (or the only) source.
     *
     * @param  array<int,array<string,mixed>>  $rows
     */
    private function printOverlap(array $rows): void
    {
        $matched = array_filter($rows, fn ($row) => (int) ($row['matched_product_id'] ?? 0) > 0);
        $supplierId = $this->supplierId();
        $others = DB::table('supplier_products as sp')
            ->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
            ->whereIn('sp.product_id', array_map(fn ($row) => (int) $row['matched_product_id'], $matched))
            ->where('sp.supplier_id', '!=', $supplierId)
            ->get(['sp.product_id', 's.code', 'sp.price_byn', 'sp.in_stock'])
            ->groupBy('product_id');
        $cards = DB::table('products')->whereIn('id', array_map(fn ($row) => (int) $row['matched_product_id'], $matched))
            ->get(['id', 'price', 'is_active'])->keyBy('id');

        $brands = [];
        foreach ($rows as $row) {
            $brand = Str::slug((string) $row['brand'], '_') ?: 'none';
            $brands[$brand] ??= ['rows' => 0, 'in_stock' => 0, 'matched' => 0, 'shared' => 0, 'maitek_cheaper' => 0, 'other_cheaper' => 0];
            $brands[$brand]['rows']++;
            $brands[$brand]['in_stock'] += (int) $row['in_stock'];
            $productId = (int) ($row['matched_product_id'] ?? 0);
            if ($productId <= 0) {
                continue;
            }
            $brands[$brand]['matched']++;
            $card = $cards->get($productId);
            $list = $others->get($productId, collect());
            if ($list->isNotEmpty()) {
                $brands[$brand]['shared']++;
                $cheapest = $list->filter(fn ($item) => (float) $item->price_byn > 0)->min(fn ($item) => (float) $item->price_byn);
                if ($cheapest && $row['price_byn']) {
                    $brands[$brand][(float) $row['price_byn'] <= $cheapest ? 'maitek_cheaper' : 'other_cheaper']++;
                }
            }
            foreach ($list->isEmpty() ? [null] : $list as $other) {
                $this->line(sprintf('audit.maitek.overlap=%d:%s:%s:%s:%s:%s:%s:%s:%d:%d',
                    $productId, Str::slug((string) $row['brand']), Str::slug((string) $row['match_confidence']), $other ? Str::slug((string) $other->code) : 'only',
                    $this->moneyText($other?->price_byn), $this->moneyText($row['price_byn']), $this->moneyText($row['retail_byn']), $this->moneyText($card?->price),
                    $other ? (int) $other->in_stock : 0, (int) $row['in_stock']));
            }
        }
        foreach ($brands as $brand => $counts) {
            foreach ($counts as $key => $value) {
                $this->line("metric.maitek.b_{$brand}_{$key}={$value}");
            }
        }
    }

    private function moneyText(mixed $value): string
    {
        return $value === null || (float) $value <= 0 ? '0' : (string) round((float) $value);
    }

    private function report(array $rows): int
    {
        $this->newLine();
        $this->table(['metric', 'count'], [
            ['parsed rows', count($rows)],
            ['with source_url', count(array_filter($rows, fn ($row) => ! empty($row['source_url'])))],
            ['in stock', count(array_filter($rows, fn ($row) => $row['in_stock']))],
        ]);

        $this->info('Actions:');
        $this->table(['action', 'count'], $this->counts($rows, 'action'));

        $this->info('Brands:');
        $this->table(['brand', 'count'], $this->counts($rows, 'brand'));

        $this->info('Match confidence:');
        $this->table(['confidence', 'count'], $this->counts(array_filter($rows, fn ($row) => $row['matched_product_id'] !== null), 'match_confidence'));

        $this->info('Examples:');
        $this->table(
            ['gid', 'row', 'brand', 'name', 'opt', 'retail', 'qty', 'action', 'match', 'source'],
            array_map(fn ($row) => [
                $row['gid'],
                $row['sheet_row'],
                $row['brand'],
                mb_substr($row['name'], 0, 34),
                $row['price_byn'] ?? '-',
                $row['retail_byn'] ?? '-',
                $row['stock_quantity'] ?? $row['stock_text'],
                $row['action'],
                $row['matched_product_id'] ?: '-',
                $row['source_url'] ? mb_substr($row['source_url'], 0, 46) : '-',
            ], array_slice($rows, 0, 15))
        );

        $this->line('Next: run with --apply to update matched supplier links; add --create-new only after reviewing create_candidate rows.');

        $reportPath = trim((string) ($this->option('candidate-report') ?? ''));
        if ($reportPath !== '') {
            $this->writeCandidateReport($rows, $reportPath);
        }

        return self::SUCCESS;
    }

    private function writeCandidateReport(array $rows, string $path): void
    {
        $candidates = array_values(array_filter($rows, fn ($row) => $row['action'] === 'create_candidate'));
        if ($candidates === []) {
            $this->info('Candidate report skipped: no create_candidate rows.');
            return;
        }

        if (! preg_match('/^[a-zA-Z]:[\\\\\\/]/', $path) && ! str_starts_with($path, '/') && ! str_starts_with($path, '\\')) {
            $path = base_path($path);
        }

        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $handle = fopen($path, 'wb');
        if ($handle === false) {
            $this->warn('Candidate report failed: cannot write ' . $path);
            return;
        }

        fputcsv($handle, [
            'gid',
            'sheet_row',
            'brand',
            'name',
            'supplier_article',
            'price_byn',
            'retail_byn',
            'stock_quantity',
            'source_url',
            'signature',
            'suggestions',
        ]);

        foreach ($candidates as $row) {
            fputcsv($handle, [
                $row['gid'],
                $row['sheet_row'],
                $row['brand'],
                $row['name'],
                $row['supplier_article'],
                $row['price_byn'],
                $row['retail_byn'],
                $row['stock_quantity'],
                $row['source_url'],
                $this->modelSignature($row['brand'] . ' ' . $row['name']),
                implode(' || ', $this->candidateSuggestions($row)),
            ]);
        }

        fclose($handle);
        $this->info(sprintf('Candidate report written: %s (%d rows)', $path, count($candidates)));
    }

    /**
     * @return string[]
     */
    private function candidateSuggestions(array $row): array
    {
        $tokens = $this->importantTokens($row['brand'] . ' ' . $row['name']);
        if ($tokens === []) {
            return [];
        }

        $query = DB::table('products')
            ->leftJoin('brands', 'brands.id', '=', 'products.brand_id')
            ->where('products.is_archived', false)
            ->select('products.id', 'products.sku', 'products.name', 'brands.name as brand');

        $query->where(function ($q) use ($tokens) {
            foreach (array_slice($tokens, 0, 5) as $token) {
                $q->orWhere('products.name', 'like', '%' . $token . '%');
            }
        });

        $sourceKey = $this->nameKey($row['brand'] . ' ' . $row['name']);
        $results = [];
        foreach ($query->limit(80)->get() as $product) {
            $candidateKey = $this->nameKey((string) $product->name);
            similar_text($sourceKey, $candidateKey, $score);
            if ($score < 35) {
                continue;
            }

            $results[] = [
                'score' => $score,
                'label' => sprintf(
                    '%d [%s] %s | %s',
                    (int) $product->id,
                    (string) $product->sku,
                    (string) ($product->brand ?? '-'),
                    (string) $product->name
                ),
            ];
        }

        usort($results, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_map(
            fn ($item) => sprintf('%.0f%% %s', $item['score'], $item['label']),
            array_slice($results, 0, 5)
        );
    }

    /**
     * @return string[]
     */
    private function importantTokens(string $value): array
    {
        $key = $this->nameKey($value);
        $tokens = preg_split('/\s+/u', $key, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stop = array_fill_keys([
            'котел',
            'котёл',
            'котлы',
            'электрический',
            'твердотопливный',
            'для',
            'и',
            'с',
            'на',
            'в',
            'стэн',
            'sten',
            'каракан',
            'greolit',
            'греолит',
            'new',
        ], true);

        $tokens = array_values(array_unique(array_filter($tokens, function ($token) use ($stop) {
            return mb_strlen($token) >= 3 && ! isset($stop[$token]);
        })));

        usort($tokens, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));

        return $tokens;
    }

    private function applyRows(array $rows, bool $createNew): int
    {
        $now = now();
        $supplierId = $this->ensureSupplier($now);
        $syncId = $this->ensureSync($now);
        $stats = array_fill_keys(['matched', 'created', 'updated_retail', 'shared_other_cheaper', 'skipped', 'errors'], 0);
        $touchedProductIds = [];
        $keptProductIds = [];

        foreach ($rows as $row) {
            try {
                $productId = (int) ($row['matched_product_id'] ?? 0);
                $created = false;
                $createTen = (bool) $this->option('create-new-teny') && $this->isTen($row);
                if ($productId <= 0 && ($createNew || $createTen) && $row['action'] === 'create_candidate' && ! in_array($this->brandKey($row['brand']), self::NO_CREATE_BRANDS, true)) {
                    $productId = $this->createProduct($row, $now);
                    if ($createTen && ! $createNew) {
                        // A card without a photo stays hidden (product card standard) until a manager adds one.
                        DB::table('products')->where('id', $productId)->update(['is_active' => false]);
                    }
                    $row['matched_product_id'] = $productId;
                    $row['match_confidence'] = 'created_from_price';
                    $stats['created']++;
                    $created = true;
                }

                if ($productId <= 0) {
                    $stats['skipped']++;
                    continue;
                }

                // The owner's rule: where Maitek is the supplier (the only one or the cheapest), its RRP is the
                // storefront price and the other syncs leave products.price alone; where another supplier buys
                // cheaper, that supplier keeps the retail.
                $this->syncRetail($row, $productId, $supplierId, $now, $stats, $created || $this->isTen($row) || ! $this->isResold($row, $productId));

                // Maitek is a regular supplier: its price, quantity and stock are kept for every card of its price,
                // also when another supplier carries the card cheaper (the cheaper one still wins the purchase).
                if (! $created && $this->isResold($row, $productId)) {
                    $stats['shared_other_cheaper']++;
                }

                $this->upsertSupplierProduct($row, $productId, $supplierId, $syncId, $now);
                $touchedProductIds[] = $productId;
                $stats['matched']++;

                if ($created && (bool) $this->option('enrich-created') && ! empty($row['source_url'])) {
                    $product = \App\Models\Product::find($productId);
                    if ($product) {
                        app(ProductSourceEnricher::class)->enrich($product, (string) $row['source_url'], [
                            'dry_run' => false,
                            'force' => true,
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                $stats['errors']++;
                $this->warn(sprintf('[error] %s: %s', $row['name'], $e->getMessage()));
            }
        }

        $stats['missing_marked_out'] = 0;
        if ($this->isFullRun() && $touchedProductIds !== []) {
            // A row gone from the price means the supplier no longer offers it: keep the link, drop the stock.
            $missing = DB::table('supplier_products')
                ->where('supplier_id', $supplierId)
                ->whereNotNull('product_id')
                ->whereNotIn('product_id', array_unique(array_merge($touchedProductIds, $keptProductIds)))
                ->where(fn ($q) => $q->where('in_stock', true)->orWhere('stock_quantity', '>', 0));
            $missingProductIds = (clone $missing)->pluck('product_id')->map(fn ($id) => (int) $id)->all();
            $stats['missing_marked_out'] = (clone $missing)->update([
                'in_stock' => false,
                'stock_quantity' => 0,
                'stock_status' => 'out_of_stock',
                'stock_text' => 'нет в прайсе',
                'delivery_days' => null,
                'last_stock_synced_at' => $now,
                'updated_at' => $now,
            ]);
            $touchedProductIds = array_merge($touchedProductIds, $missingProductIds);
        }

        // Cards Maitek was taken off also need their availability recounted from the remaining suppliers.
        app(SupplierProductAvailabilityService::class)->refreshMany(array_merge($touchedProductIds, $keptProductIds), $now);
        foreach ($stats as $key => $value) {
            $this->line('metric.maitek.apply_' . $key . '=' . $value);
        }

        $this->table(['metric', 'count'], array_map(fn ($key, $value) => [$key, $value], array_keys($stats), array_values($stats)));

        return $stats['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function upsertSupplierProduct(array $row, int $productId, int $supplierId, ?int $syncId, $now): void
    {
        $productSku = (string) DB::table('products')->where('id', $productId)->value('sku');
        $payload = [
            'supplier_sync_id' => $syncId,
            'product_id' => $productId,
            'product_sku' => $productSku,
            'supplier_article' => $row['supplier_article'],
            'supplier_article_normalized' => $row['norm_article'],
            'supplier_name' => trim($row['brand'] . ' ' . $row['name']),
            'source_url' => $row['source_url'] ?: null,
            'price' => $row['price_byn'],
            'currency' => 'BYN',
            'currency_rate' => 1,
            'price_byn' => $row['price_byn'],
            'in_stock' => $row['in_stock'],
            'stock_quantity' => $row['stock_quantity'],
            'stock_status' => $row['in_stock'] ? 'in_stock' : 'out_of_stock',
            'stock_text' => $row['stock_text'] !== '' ? $row['stock_text'] : null,
            'delivery_days' => $row['in_stock'] ? 0 : null,
            'last_stock_synced_at' => $now,
            'match_status' => 'matched',
            'match_confidence' => $row['match_confidence'],
            'raw' => json_encode([
                'gid' => $row['gid'],
                'sheet_row' => $row['sheet_row'],
                'brand' => $row['brand'],
                'country' => $row['country'],
                'warranty' => $row['warranty'],
                'retail_byn' => $row['retail_byn'],
                'short_description' => $row['short_description'],
            ], JSON_UNESCAPED_UNICODE),
            'last_synced_at' => $now,
            'updated_at' => $now,
        ];

        if (Schema::hasColumn('supplier_products', 'supplier_article_compact')) {
            $payload['supplier_article_compact'] = $this->compactArticle($row['supplier_article']);
        }

        $existingId = DB::table('supplier_products')
            ->where('supplier_id', $supplierId)
            ->where('product_id', $productId)
            ->value('id');

        if ($existingId) {
            DB::table('supplier_products')->where('id', $existingId)->update($payload);
            return;
        }

        DB::table('supplier_products')->updateOrInsert(
            ['supplier_id' => $supplierId, 'supplier_article_normalized' => $row['norm_article']],
            $payload + ['created_at' => $now]
        );
    }

    private function createProduct(array $row, $now): int
    {
        $brandId = $row['brand_id'] ?? $this->findOrCreateBrand($row['brand'], $now);
        // «HOTEX BE 4 кВт», «ЭВПМ-3 Сангай» already name the brand: do not put it in front twice.
        $name = str_contains(mb_strtolower($row['name']), mb_strtolower($row['brand'])) ? $row['name'] : trim($row['brand'] . ' ' . $row['name']);

        return (int) DB::table('products')->insertGetId([
            'category_id' => (int) $row['category_id'],
            'brand_id' => $brandId,
            'name' => $name,
            'slug' => $this->uniqueSlug($name),
            'h1' => $name,
            'sku' => $this->nextSku(),
            'price' => $row['retail_byn'] ?? 0,
            'currency' => 'BYN',
            'content' => $row['short_description'],
            'short_description' => $row['short_description'],
            'images' => json_encode([]),
            'specs' => json_encode([]),
            'service_info' => json_encode(array_filter([
                ['name' => 'Гарантия', 'value' => $row['warranty']],
                ['name' => 'Страна', 'value' => $row['country']],
            ], fn ($item) => trim((string) $item['value']) !== ''), JSON_UNESCAPED_UNICODE),
            'unit' => 'шт',
            'warranty' => $row['warranty'] !== '' ? $row['warranty'] : null,
            'is_active' => true,
            'is_archived' => false,
            'in_stock' => $row['in_stock'],
            'stock_qty' => $row['stock_quantity'],
            'availability_status' => $row['in_stock'] ? 'in_stock' : 'out_of_stock',
            'is_new' => true,
            'meta_title' => $name . ' купить в %city%',
            'meta_description' => $name . ' — купить в Беларуси.',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function findOrCreateBrand(string $name, $now): int
    {
        $key = $this->brandKey($name);
        if (isset($this->brandByKey[$key])) {
            return $this->brandByKey[$key];
        }

        $id = (int) DB::table('brands')->insertGetId([
            'name' => $name,
            'slug' => $this->uniqueBrandSlug($name),
            'h1' => $name,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->brandByKey[$key] = $id;
        $this->brandNameById[$id] = $name;

        return $id;
    }

    private function ensureSupplier($now): int
    {
        $existing = DB::table('suppliers')->where('code', self::SUPPLIER_CODE)->first();
        if ($existing) {
            DB::table('suppliers')->where('id', $existing->id)->update([
                'name' => self::SUPPLIER_NAME,
                'currency' => 'BYN',
                'currency_rate' => 1,
                'contact' => self::SOURCE_URL,
                'is_active' => true,
                'updated_at' => $now,
            ]);
            return (int) $existing->id;
        }

        return (int) DB::table('suppliers')->insertGetId([
            'code' => self::SUPPLIER_CODE,
            'name' => self::SUPPLIER_NAME,
            'currency' => 'BYN',
            'currency_rate' => 1,
            'contact' => self::SOURCE_URL,
            'notes' => 'Цены и остатки из Google Sheets. Source URL берется из ссылок в прайсе.',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function ensureSync($now): ?int
    {
        if (! Schema::hasTable('supplier_syncs')) {
            return null;
        }

        DB::table('supplier_syncs')->updateOrInsert(
            ['key' => self::SYNC_KEY],
            [
                'name' => self::SUPPLIER_NAME,
                'code' => self::SUPPLIER_CODE,
                'title' => 'Майтек Групп: цены и остатки',
                'description' => 'Google Sheets прайс: СТЭН, Каракан, Greolit. Обновляет supplier_products и source_url.',
                'command' => 'supplier:sync-maitek-group',
                'source_url' => self::SOURCE_URL,
                'image_disk_path' => 'img/products/maitek-group',
                'is_active' => true,
                'last_run_at' => $now,
                'updated_at' => $now,
                'created_at' => $now,
            ]
        );

        return (int) DB::table('supplier_syncs')->where('key', self::SYNC_KEY)->value('id');
    }

    /** @param array<string,int> $stats */
    private function syncRetail(array $row, int $productId, int $supplierId, $now, array &$stats, bool $maitekSupplies): void
    {
        if (! (bool) $this->option('sync-retail-prices')) {
            return;
        }
        $card = DB::table('products')->where('id', $productId)->first(['price', 'retail_supplier_id']);
        if (! $card) {
            return;
        }
        if (! $maitekSupplies || $row['retail_byn'] === null || (float) $row['retail_byn'] <= 0) {
            if ((int) $card->retail_supplier_id === $supplierId) {
                // Another supplier became cheaper: hand the retail back to it.
                DB::table('products')->where('id', $productId)->update(['retail_supplier_id' => null, 'updated_at' => $now]);
            }
            $stats['retail_left_to_other'] = ($stats['retail_left_to_other'] ?? 0) + (int) ! $maitekSupplies;

            return;
        }
        $update = ['retail_supplier_id' => $supplierId];
        if (abs((float) $card->price - (float) $row['retail_byn']) > 0.005) {
            $update['price'] = $row['retail_byn'];
            $stats['updated_retail']++;
        }
        if ((int) $card->retail_supplier_id !== $supplierId || isset($update['price'])) {
            DB::table('products')->where('id', $productId)->update($update + ['updated_at' => $now]);
        }
    }

    /** Heating elements of the «ТЭНы» tab: their storefront price is always Maitek's RRP. */
    private function isTen(array $row): bool
    {
        return (string) ($row['gid'] ?? '') === self::TENY_GID || preg_match(self::TENY_NAME_PATTERN, (string) $row['name']) === 1;
    }

    /** Maitek is a reseller of a card when another supplier carries it at a lower (or equal) cost. */
    private function isResold(array $row, int $productId): bool
    {
        if (! isset($this->sharedProductIds[$productId])) {
            return false;
        }
        $other = $this->otherCostByProduct[$productId] ?? null;

        return $other === null || $row['price_byn'] === null || $other <= (float) $row['price_byn'];
    }

    /** Only a run over the whole default price may decide that a stored link has left it. */
    private function isFullRun(): bool
    {
        return ! (bool) $this->option('all-brands')
            && $this->csvOption('gid') === []
            && $this->csvOption('brand') === []
            && ! (bool) $this->option('available-only')
            && $this->option('limit') === null
            && (int) $this->option('offset') === 0
            && ! $this->option('sheet-url');
    }

    private function supplierId(): int
    {
        return (int) (DB::table('suppliers')->where('code', self::SUPPLIER_CODE)->value('id') ?? 0);
    }

    /**
     * @return array<string,int>
     */
    private function counts(array $rows, string $key): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $value = (string) ($row[$key] ?? '-');
            $value = $value !== '' ? $value : '-';
            $counts[$value] = ($counts[$value] ?? 0) + 1;
        }
        arsort($counts);

        return array_map(fn ($key, $value) => [$key, $value], array_keys($counts), array_values($counts));
    }

    /**
     * @return array<string,bool>
     */
    private function brandFilter(): array
    {
        $brands = $this->csvOption('brand');
        if ($brands === []) {
            $brands = self::DEFAULT_BRANDS;
        }

        return array_fill_keys(array_map(fn ($brand) => $this->brandKey($brand), $brands), true);
    }

    /**
     * @return string[]
     */
    private function csvOption(string $name): array
    {
        $values = $this->option($name) ?: [];
        if (! is_array($values)) {
            $values = [$values];
        }

        $result = [];
        foreach ($values as $value) {
            foreach (explode(',', (string) $value) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $result[] = $part;
                }
            }
        }

        return array_values(array_unique($result));
    }

    protected function fetch(string $url): ?string
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 60,
                'follow_location' => 1,
                'max_redirects' => 10,
                'header' => "User-Agent: Mozilla/5.0 (compatible; KotlovBot/1.0)\r\nAccept: */*\r\n",
            ],
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
            ],
        ]);

        $content = @file_get_contents($url, false, $context);

        return $content === false ? null : $content;
    }

    private function clean(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = str_replace(["\xc2\xa0", "\r"], [' ', ''], $value);
        $value = preg_replace('/[ \t]+/u', ' ', $value) ?? $value;
        $value = preg_replace("/\n{3,}/u", "\n\n", $value) ?? $value;

        return trim($value);
    }

    private function firstNonEmpty(string ...$values): string
    {
        foreach ($values as $value) {
            $value = $this->clean($value);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function normArticle(string $value): string
    {
        $value = mb_strtoupper(trim($value));
        $value = strtr($value, ['А' => 'A', 'В' => 'B', 'Е' => 'E', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'У' => 'Y', 'Х' => 'X']);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    private function compactArticle(string $value): string
    {
        return preg_replace('/[^A-ZА-ЯЁ0-9]+/u', '', $this->normArticle($value)) ?? '';
    }

    private function brandKey(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = str_replace('ё', 'е', $value);

        return $value;
    }

    private function sourceKey(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        $parts = parse_url($value);
        $host = mb_strtolower((string) ($parts['host'] ?? ''));
        $path = trim((string) ($parts['path'] ?? ''), '/');

        return $host . '/' . $path;
    }

    /** A factory code such as GCDG8K6A / 0DAC4YYA: latin letters and digits, both present, 6+ chars. */
    private function factoryCode(string $value): string
    {
        $value = strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', $value) ?? '');

        return strlen($value) >= 6 && preg_match('/[A-Z]/', $value) && preg_match('/\d/', $value) ? $value : '';
    }

    /**
     * The latin model of a title without the brand: «Газовый котел Ferroli Vitabel HF32» and «VITABEL HF 32»
     * both give «vitabelhf32». Empty for titles without a latin model with a digit.
     */
    private function latinModel(string $name, string $brand): string
    {
        $value = mb_strtolower($name);
        $value = str_replace(mb_strtolower(trim($brand)), ' ', $value);
        $value = preg_replace('/[^a-z0-9]+/', '', $value) ?? '';

        return preg_match('/[a-z]{2}/', $value) && preg_match('/\d/', $value) ? $value : '';
    }

    private function nameKey(string $value): string
    {
        $value = mb_strtolower($value);
        $value = str_replace(['ё', '"', "'", '«', '»', '¼', '½', '¾'], ['е', '', '', '', '', ' 1/4', ' 1/2', ' 3/4'], $value);
        $value = preg_replace('/[^a-zа-я0-9]+/u', ' ', $value) ?? $value;

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    private function modelKey(string $name, string $brand): string
    {
        $name = $this->nameKey($name);
        $brand = $this->nameKey($brand);
        if ($brand !== '') {
            $name = trim(preg_replace('/\b' . preg_quote($brand, '/') . '\b/u', '', $name) ?? $name);
        }

        foreach (['котел', 'котёл', 'печь', 'дымоход', 'клапан', 'заглушка', 'переходник'] as $word) {
            $name = trim(preg_replace('/\b' . preg_quote($word, '/') . '\b/u', '', $name) ?? $name);
        }

        return trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    }

    private function modelSignature(string $value): string
    {
        $value = $this->nameKey($value);
        $words = [
            'котел',
            'котёл',
            'котлы',
            'электрический',
            'твердотопливный',
            'уличный',
            'печь',
            'дымоход',
            'клапан',
            'заглушка',
            'переходник',
            'для',
            'и',
            'с',
            'на',
            'в',
            'стэн',
            'sten',
            'каракан',
            'greolit',
            'греолит',
            'new',
        ];

        foreach ($words as $word) {
            $value = trim(preg_replace('/\b' . preg_quote($word, '/') . '\b/u', ' ', $value) ?? $value);
        }

        $value = preg_replace('/\bквт\b/u', ' ', $value) ?? $value;
        $value = preg_replace('/\bkw\b/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return preg_replace('/[^a-zа-яё0-9]+/u', '', $value) ?? '';
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'maitek-product';
        $slug = $base;
        $i = 2;

        while (DB::table('products')->where('slug', $slug)->exists()) {
            $slug = $base . '-' . $i++;
        }

        return $slug;
    }

    private function uniqueBrandSlug(string $name): string
    {
        $base = Str::slug($name) ?: Str::random(8);
        $slug = $base;
        $i = 2;

        while (DB::table('brands')->where('slug', $slug)->exists()) {
            $slug = $base . '-' . $i++;
        }

        return $slug;
    }

    private function nextSku(): string
    {
        $max = DB::table('products')
            ->where('sku', 'like', 'KOTLOV-%')
            ->pluck('sku')
            ->map(fn ($sku) => preg_match('/^KOTLOV-(\d+)$/', (string) $sku, $match) ? (int) $match[1] : 0)
            ->max() ?? 0;

        $next = max(0, (int) $max) + 1;
        do {
            $sku = sprintf('KOTLOV-%06d', $next++);
        } while (DB::table('products')->where('sku', $sku)->exists());

        return $sku;
    }
}
