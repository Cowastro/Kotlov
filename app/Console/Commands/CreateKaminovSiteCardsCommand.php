<?php

namespace App\Console\Commands;

use App\Services\SupplierProductAvailabilityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates hidden cards for stoves that Лигмет sells on its storefront 100kaminov.by but leaves out of the price
 * list (BULIK, newer Stoker models and the like). Each card gets a Лигмет offer with the storefront URL, retail and
 * availability; `supplier:enrich-100kaminov --publish` then adds photos, specs and text and publishes it.
 *
 *   php artisan supplier:create-100kaminov-cards                # dry run
 *   php artisan supplier:create-100kaminov-cards --apply
 */
class CreateKaminovSiteCardsCommand extends Command
{
    protected $signature = 'supplier:create-100kaminov-cards
        {--apply : Create the cards (default: dry run)}
        {--brands= : Create cards only for these catalogue brands, comma-separated (others are only reported)}
        {--limit= : Process at most N storefront products}
        {--pages=20 : Max listing pages per section}
        {--sleep=500 : Delay between requests, ms}
        {--snapshot= : Read listings and page brands from this snapshot JSON instead of the storefront}
        {--snapshot-fallback= : Try the live storefront first; if it refuses our server, read this snapshot instead}
        {--max-page-fetches=40 : Live product pages fetched for an unknown brand per run (the storefront bans bursts)}';

    protected $description = 'Create hidden Лигмет cards for 100kaminov.by stoves that are missing from the price list';

    private const BASE = 'https://100kaminov.by';

    private const SUPPLIER_CODE = 'ligmet';

    /** Storefront section => catalogue section slug for new cards («печь-камин» in a dacha stove name wins). */
    private const SECTIONS = [
        '/g6149555-pechi-dlya-dachi' => 'peci-drovianye-otopitelnye',
        '/g768157-pechi-kaminy' => 'pechi-kaminy',
        '/g941406-kaminnye-topki' => 'topki',
        '/g5487986-pechi-dlya-bani' => 'drovianye-peci-bannye',
    ];

    /** Name token => catalogue brand: the storefront «brand» is the factory (Stoker is filed under «Ермак»). */
    private const NAME_BRANDS = [
        'stoker' => 'Stoker', 'варвара' => 'Варвара', 'bulik' => 'Берёзка', 'омега' => 'Омега',
        'comfortprom' => 'ComfortProm', 'kratki' => 'Kratki', 'invicta' => 'Invicta', 'mbs' => 'MBS',
        'blist' => 'Blist', 'nordflam' => 'Nordflam', 'fireway' => 'FireWay', 'panadero' => 'Panadero',
        'пегас' => 'Pegas', 'pegas' => 'Pegas', 'ермак' => 'Ермак', 'ermak' => 'Ермак',
        'plamen' => 'Plamen', 'bella thalia' => 'Bella Thalia', 'thalia' => 'Bella Thalia', 'astov' => 'Astov',
        'согрей' => 'Согрей', 'ферингер' => 'Ферингер', 'everest' => 'Эверест', 'эверест' => 'Эверест',
        'везувий' => 'Везувий', 'теплодар' => 'Теплодар', 'термофор' => 'Термофор', 'tmf' => 'TMF',
        'мета' => 'МЕТА-БЕЛ', 'этна' => 'Этна', 'термокрафт' => 'Термокрафт', 'ildnord' => 'Ildnord',
    ];

    private const GENERIC_WORDS = [
        'ПЕЧЬ', 'ПЕЧЬ-КАМИН', 'КАМИН', 'КАМИННАЯ', 'ТОПКА', 'ОТОПИТЕЛЬНАЯ', 'ОТОПИТЕЛЬНО-ВАРОЧНАЯ', 'ВАРОЧНАЯ',
        'ДРОВЯНАЯ', 'БАННАЯ', 'ДЛЯ', 'БАНИ', 'ЧУГУННАЯ', 'СТАЛЬНАЯ', 'НА', 'ДРОВАХ', 'ПЛИТА', 'С',
    ];

    private array $stats = [
        'storefront' => 0, 'in_price' => 0, 'linked_existing' => 0, 'other_supplier_brand' => 0,
        'snapshot_sections' => 0, 'markdown' => 0, 'no_brand' => 0, 'other_brand' => 0, 'create' => 0, 'created' => 0, 'errors' => 0,
    ];

    /** @var array{listings?:array<string,list<array>>,cards?:array<string,array>}|null */
    private ?array $snapshot = null;

    /** Snapshot read only when the live storefront fails (--snapshot-fallback). */
    private ?array $fallback = null;

    private int $pageFetches = 0;

    public function handle(): int
    {
        if ($source = $this->option('snapshot')) {
            $this->snapshot = json_decode((string) file_get_contents(base_path((string) $source)), true) ?: [];
        }
        if ($source = $this->option('snapshot-fallback')) {
            $this->fallback = json_decode((string) file_get_contents(base_path((string) $source)), true) ?: [];
        }
        $apply = (bool) $this->option('apply');
        $limit = $this->option('limit') !== null ? (int) $this->option('limit') : PHP_INT_MAX;
        $sid = (int) (DB::table('suppliers')->where('code', self::SUPPLIER_CODE)->value('id') ?? 0);
        if ($sid === 0) {
            $this->error('Supplier «ligmet» not found.');

            return self::FAILURE;
        }

        $known = [];
        DB::table('supplier_products')->where('supplier_id', $sid)->get(['supplier_article', 'source_url'])
            ->each(function ($row) use (&$known) {
                $known['a:'.mb_strtoupper(trim((string) $row->supplier_article))] = true;
                $path = (string) parse_url((string) $row->source_url, PHP_URL_PATH);
                if ($path !== '' && $path !== '/') {
                    $known['u:'.$path] = true;
                }
            });

        $touched = [];
        $processed = 0;
        foreach (self::SECTIONS as $path => $categorySlug) {
            foreach ($this->listing($path) as $item) {
                if ($processed++ >= $limit) {
                    break 2;
                }
                $this->stats['storefront']++;
                try {
                    $pid = $this->handleItem($item, $categorySlug, $sid, $known, $apply);
                    if ($pid !== null) {
                        $touched[] = $pid;
                    }
                } catch (\Throwable $e) {
                    $this->stats['errors']++;
                    $this->warn('error '.$item['deal_id'].': '.$e->getMessage());
                }
            }
        }

        if ($apply) {
            app(SupplierProductAvailabilityService::class)->refreshMany($touched, now());
        }
        foreach ($this->stats as $key => $value) {
            $this->line("metric.k100_cards.{$key}={$value}");
        }

        return $this->stats['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<array{deal_id:string,name:string,sku:string,price:float,url:string,in_stock:bool}> */
    private function listing(string $path): array
    {
        if ($this->snapshot !== null) {
            return array_values($this->snapshot['listings'][$path] ?? []);
        }
        $live = $this->liveListing($path);
        if ($live === [] && $this->fallback !== null) {
            $this->warn("storefront refused {$path}: using the snapshot");
            $this->stats['snapshot_sections']++;

            return array_values($this->fallback['listings'][$path] ?? []);
        }

        return $live;
    }

    private function liveListing(string $path): array
    {
        $items = [];
        for ($page = 1; $page <= (int) $this->option('pages'); $page++) {
            $html = $this->fetch(self::BASE.$path.($page > 1 ? '/page_'.$page : ''));
            if ($html === null) {
                break;
            }
            $new = 0;
            foreach ($this->products($html) as $item) {
                if (! isset($items[$item['url']])) {
                    $items[$item['url']] = $item;
                    $new++;
                }
            }
            if ($new === 0) {
                break;
            }
            usleep((int) $this->option('sleep') * 1000);
        }

        return array_values($items);
    }

    /** Products of a listing page, read from its JSON-LD blocks. */
    public function products(string $html): array
    {
        $out = [];
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $blocks);
        foreach ($blocks[1] as $json) {
            $data = json_decode($json, true);
            if (! is_array($data) || ($data['@type'] ?? '') !== 'Product') {
                continue;
            }
            $url = (string) ($data['offers']['url'] ?? '');
            if (! preg_match('#^/p(\d+)-#', $url, $m)) {
                continue;
            }
            $out[] = [
                'deal_id' => $m[1],
                'name' => trim(html_entity_decode((string) ($data['name'] ?? ''), ENT_QUOTES, 'UTF-8')),
                'sku' => trim((string) ($data['sku'] ?? '')),
                'price' => (float) ($data['offers']['price'] ?? 0),
                'url' => $url,
                'in_stock' => str_ends_with((string) ($data['offers']['availability'] ?? ''), 'InStock'),
            ];
        }

        return $out;
    }

    private function handleItem(array $item, string $categorySlug, int $sid, array &$known, bool $apply): ?int
    {
        $catalogSlug = $categorySlug === 'peci-drovianye-otopitelnye' && preg_match('/печь-камин|камин /u', mb_strtolower($item['name']))
            ? 'pechi-kaminy'
            : $categorySlug;
        if (($item['sku'] !== '' && isset($known['a:'.mb_strtoupper($item['sku'])])) || isset($known['u:'.$item['url']])) {
            $this->audit($item, 'in_price', '', $catalogSlug);
            $this->stats['in_price']++;

            return null;
        }
        if (preg_match('/уценк/u', mb_strtolower($item['name']))) {
            $this->stats['markdown']++;

            return null;
        }

        $brand = $this->brandFromName($item['name']) ?? $this->pageBrand($item['url']);
        if ($brand === null || $brand === '') {
            $this->audit($item, 'no_brand', '', $catalogSlug);
            $this->stats['no_brand']++;

            return null;
        }
        $brandId = (int) (DB::table('brands')->whereRaw('LOWER(REPLACE(REPLACE(name, ?, ?), ?, ?)) = ?', ['ё', 'е', 'Ё', 'Е', $this->lower($brand)])->value('id') ?? 0);

        if ($brandId > 0) {
            $existing = $this->existingCard($brandId, $brand, $item['name']);
            if ($existing !== null) {
                $this->audit($item, 'linked_existing', $brand, $catalogSlug);
                $this->stats['linked_existing']++;
                if ($apply) {
                    $this->upsertOffer($item, $existing, $sid, 'site_existing');
                    $known['u:'.$item['url']] = true;
                }

                return $apply ? $existing : null;
            }
            // Brands that come from their own supplier (Везувий, Теплодар, Термофор…) are not duplicated from here.
            $otherSupplier = DB::table('supplier_products as sp')
                ->join('products as p', 'p.id', '=', 'sp.product_id')
                ->where('p.brand_id', $brandId)
                ->where('sp.supplier_id', '!=', $sid)
                ->exists();
            if ($otherSupplier) {
                $this->audit($item, 'other_supplier_brand', $brand, $catalogSlug);
                $this->stats['other_supplier_brand']++;

                return null;
            }
        }

        $allowed = array_filter(array_map(fn ($b) => $this->lower($b), explode(',', (string) $this->option('brands'))));
        if ($allowed !== [] && ! in_array($this->lower($brand), $allowed, true)) {
            $this->audit($item, 'other_brand', $brand, $catalogSlug);
            $this->stats['other_brand']++;

            return null;
        }

        $this->audit($item, 'create', $brand, $catalogSlug);
        $this->stats['create']++;
        if (! $apply) {
            return null;
        }

        $categoryId = (int) (DB::table('categories')->where('slug', $catalogSlug)->value('id') ?? 0);
        if ($categoryId === 0) {
            throw new \RuntimeException("category {$catalogSlug} not found");
        }
        $brandId = $brandId ?: $this->createBrand($brand);
        $pid = $this->createCard($item, $brandId, $categoryId);
        $this->upsertOffer($item, $pid, $sid, 'site_created');
        $known['u:'.$item['url']] = true;
        $this->stats['created']++;

        return $pid;
    }

    private function audit(array $item, string $action, string $brand, string $category): void
    {
        $brandKey = trim((string) preg_replace('/[^a-z0-9]+/', '_', Str::lower(Str::ascii($brand))), '_') ?: 'none';
        $this->line("audit.k100_cards.row={$item['deal_id']}:{$action}:{$brandKey}:{$category}");
    }

    private function brandFromName(string $name): ?string
    {
        $low = mb_strtolower($name);
        foreach (self::NAME_BRANDS as $token => $brand) {
            if (preg_match('/(?<![\p{L}\d])'.preg_quote($token, '/').'(?![\p{L}\d])/u', $low)) {
                return $brand;
            }
        }

        return null;
    }

    private function pageBrand(string $url): ?string
    {
        if ($this->snapshot !== null) {
            $brand = trim((string) ($this->snapshot['cards'][self::BASE.$url]['brand'] ?? ''));

            return $brand !== '' ? $brand : null;
        }
        $known = trim((string) ($this->fallback['cards'][self::BASE.$url]['brand'] ?? ''));
        if ($known !== '') {
            return $known;
        }
        if ($this->pageFetches++ >= (int) $this->option('max-page-fetches')) {
            return null;
        }
        $html = $this->fetch(self::BASE.$url);
        usleep((int) $this->option('sleep') * 1000);
        if ($html !== null && preg_match('/"brand"\s*:\s*"((?:\\\\.|[^"\\\\])*)"/u', $html, $m)) {
            return trim((string) json_decode('"'.$m[1].'"'));
        }

        return null;
    }

    /** An existing card of the brand with the same model words, so the storefront product is not duplicated. */
    private function existingCard(int $brandId, string $brand, string $name): ?int
    {
        $key = $this->modelKey($name, $brand);
        if ($key === '') {
            return null;
        }
        foreach (DB::table('products')->where('brand_id', $brandId)->where('is_archived', false)->get(['id', 'name']) as $p) {
            if ($this->modelKey((string) $p->name, $brand) === $key) {
                return (int) $p->id;
            }
        }

        return null;
    }

    public function modelKey(string $name, string $brand): string
    {
        $n = mb_strtoupper(str_replace(['ё', 'Ё'], ['е', 'Е'], $name));
        $n = str_replace(mb_strtoupper(str_replace(['ё', 'Ё'], ['е', 'Е'], $brand)), ' ', $n);
        $n = strtr($n, ['C' => 'С', 'A' => 'А', 'O' => 'О', 'E' => 'Е', 'P' => 'Р', 'K' => 'К', 'M' => 'М', 'T' => 'Т', 'H' => 'Н', 'B' => 'В', 'X' => 'Х']);
        preg_match_all('/[\p{L}\d]+(?:-[\p{L}\d]+)*/u', $n, $m);
        $words = array_values(array_diff($m[0], self::GENERIC_WORDS));
        sort($words);

        return implode(' ', $words);
    }

    private function lower(string $s): string
    {
        // «Bella_Thalia» in --brands stands for «Bella Thalia»: a space would split the scheduler's argument.
        return mb_strtolower(str_replace(['ё', 'Ё', '_'], ['е', 'Е', ' '], trim($s)));
    }

    private function createBrand(string $name): int
    {
        return (int) DB::table('brands')->insertGetId([
            'name' => $name, 'slug' => $this->uniqueSlug('brands', Str::slug($name) ?: 'brand'),
            'h1' => $name, 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function createCard(array $item, int $brandId, int $categoryId): int
    {
        $now = now();
        $name = $item['name'];

        return (int) DB::table('products')->insertGetId([
            'category_id' => $categoryId,
            'brand_id' => $brandId,
            'name' => $name,
            'h1' => $name,
            'sku' => $this->nextSku(),
            'slug' => $this->uniqueSlug('products', Str::slug($name) ?: 'ligmet'),
            'price' => $item['price'] > 0 ? $item['price'] : 0,
            'currency' => 'BYN',
            'images' => json_encode([]),
            'specs' => json_encode([]),
            'unit' => 'шт',
            // Photos, specs and text come from supplier:enrich-100kaminov, which publishes the card.
            'is_active' => false,
            'is_archived' => false,
            // The storefront marks almost everything «В наличии»; only Ligmet's price list may say so.
            'in_stock' => false,
            'is_new' => true,
            'meta_title' => $name.' купить в %city%',
            'meta_description' => $name.' — купить по выгодной цене в Беларуси.',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public const SHOWCASE_STOCK_STATUS = 'unknown';

    public const SHOWCASE_STOCK_TEXT = 'Наличие уточняйте (витрина 100kaminov.by)';

    private function upsertOffer(array $item, int $pid, int $sid, string $confidence): void
    {
        $now = now();
        $article = $item['sku'] !== '' ? mb_strtoupper($item['sku']) : 'K100-'.$item['deal_id'];
        $payload = [
            'supplier_article' => $article,
            'supplier_article_normalized' => $article,
            'product_id' => $pid,
            'product_sku' => (string) DB::table('products')->where('id', $pid)->value('sku'),
            'supplier_name' => $item['name'],
            'source_url' => self::BASE.$item['url'],
            'currency' => 'BYN',
            'currency_rate' => 1.0,
            // The storefront is not a stock source (nearly every item says InStock, models dropped from
            // the price list included). Stock and purchase price come only from supplier:sync-ligmet.
            'in_stock' => false,
            'stock_quantity' => null,
            'stock_status' => self::SHOWCASE_STOCK_STATUS,
            'stock_text' => self::SHOWCASE_STOCK_TEXT,
            'delivery_days' => null,
            'match_status' => 'matched',
            'match_confidence' => $confidence,
            'raw' => json_encode(['source' => '100kaminov.by', 'retail' => $item['price'], 'showcase_in_stock' => $item['in_stock']], JSON_UNESCAPED_UNICODE),
            'last_synced_at' => $now,
            'last_stock_synced_at' => $now,
            'updated_at' => $now,
        ];
        $existing = DB::table('supplier_products')->where('supplier_id', $sid)->where('product_id', $pid)->value('id');
        if ($existing) {
            // The price list stays the source of a linked card's stock and purchase price: only remember the page.
            DB::table('supplier_products')->where('id', $existing)->update(['source_url' => $payload['source_url'], 'updated_at' => $now]);

            return;
        }
        DB::table('supplier_products')->updateOrInsert(
            ['supplier_id' => $sid, 'supplier_article' => $article],
            $payload + ['created_at' => $now]
        );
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

    private function uniqueSlug(string $table, string $base): string
    {
        $slug = $base;
        $i = 2;
        while (DB::table($table)->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }

    private function fetch(string $url): ?string
    {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET', 'timeout' => 30, 'follow_location' => 1, 'max_redirects' => 5,
                'header' => "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36\r\nAccept-Language: ru-RU,ru;q=0.9",
            ],
        ]);
        // The storefront refuses bursts of requests: retry with a growing pause before giving up.
        foreach ([0, 3, 10, 30] as $pause) {
            if ($pause > 0) {
                sleep($pause);
            }
            $body = @file_get_contents($url, false, $ctx);
            if ($body !== false && strlen($body) >= 500) {
                return $body;
            }
        }

        return null;
    }
}
