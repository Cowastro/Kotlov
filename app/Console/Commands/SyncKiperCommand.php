<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierSync;
use App\Services\SupplierProductAvailabilityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

/**
 * ООО «Кипер Трэйд» (kiper.by): batteries (Security Power, CSB, Kiper), UPS, stabilizers, surge protectors.
 * One public price, price_kt.xlsx: article, name, retail / wholesale / dealer prices with VAT, stock in stars
 * («*» < 4 pcs … «*****» > 500 pcs). Our cost is the dealer column (the supplier's offer of 01.12.2026).
 *
 * Rows are linked like supplier:sync-teploshop: an existing link, then the model of the row («SPL 12-65»,
 * «GP 1272», «Slim 1000») found once in a catalogue card of the same brand. A row without a price is not linked.
 *
 *   php artisan supplier:sync-kiper --audit               # dry run: every row and its card
 *   php artisan supplier:sync-kiper --audit --unlinked    # + our batteries, UPS and stabilizers with no supplier
 *   php artisan supplier:sync-kiper --apply --sync-retail-prices
 *
 * Rows of the battery and UPS sections without a card are kept as offers (no product) for supplier:kiper-create.
 */
class SyncKiperCommand extends Command
{
    protected $signature = 'supplier:sync-kiper
        {--file= : Local .xlsx instead of the price on kiper.by}
        {--apply : Save supplier links, costs and stock}
        {--sync-retail-prices : Put the Kiper retail price on linked cards that have no other operational supplier}
        {--audit : Print one public line per price row: section, article, product id/slug and match reason}
        {--unlinked : Print catalogue batteries, UPS and stabilizers that have no supplier at all}';

    protected $description = 'ООО «Кипер Трэйд» (kiper.by): batteries, UPS, stabilizers — cost and stock for linked cards';

    public const SUPPLIER_CODE = 'kiper';

    private const SUPPLIER_NAME = 'ООО «Кипер Трэйд»';

    public const PRICE_URL = 'https://www.kiper.by/upload/price/price_kt.xlsx';

    /** Brand family => spellings in the price and in the catalogue. */
    public const BRAND_FAMILIES = [
        'security_power' => ['security power', 'securitypower'],
        'g_energy' => ['g-energy', 'g energy', 'genergy'],
        'csb' => ['csb'],
        'kiper' => ['kiper', 'кипер'],
        'mirex' => ['mirex'],
        'trojan' => ['trojan'],
        'yuasa' => ['yuasa'],
        'robiton' => ['robiton'],
        'daly' => ['daly'],
    ];

    /**
     * Sections whose rows without a card are kept as offers for supplier:kiper-create: batteries and UPS
     * (not household AA cells, Tesla batteries, Li-Ion cells, racks, BMS boards, filters).
     */
    public const CARD_SECTIONS = '/^(Аккумуляторные батареи (промышленные|тяговые)|Источники бесперебойного питания)/u';

    /** Words naming what the card is: «Аккумуляторная батарея», «ИБП», «Стабилизатор». */
    private const KINDS = '/аккумулятор|акб|ибп|бесперебойн|ups|стабилизатор|avr|сетевой фильтр|удлинител|элемент питания|батарейк/iu';

    public function handle(): int
    {
        $lock = Cache::lock('supplier:sync-kiper', 900);
        if (! $lock->get()) {
            $this->error('Синхронизация Кипера уже выполняется.');

            return self::FAILURE;
        }

        try {
            [$path, $source] = $this->resolvePrice();
            $rows = $this->parseWorkbook($path);
            if (count($rows) < 100) {
                throw new RuntimeException('Прайс Кипера вернул слишком мало строк: '.count($rows));
            }
            [$rows, $counts] = $this->classify($rows);
            foreach ($counts as $key => $value) {
                $this->line("metric.kiper.{$key}={$value}");
            }
            if ($this->option('audit')) {
                $this->audit($rows);
            }
            if ($this->option('unlinked')) {
                $this->unlinked($rows);
            }
            if (! $this->option('apply')) {
                return self::SUCCESS;
            }

            $stats = DB::transaction(fn (): array => $this->applyRows($rows, $source));
            foreach ($stats as $key => $value) {
                $this->line("metric.kiper.{$key}={$value}");
            }

            return $stats['errors'] > 0 ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    /** @return array{0: string, 1: string} local path, source */
    private function resolvePrice(): array
    {
        if ($file = $this->option('file')) {
            return [(string) $file, basename((string) $file)];
        }
        $response = Http::timeout(120)->retry(3, 2000, throw: false)
            ->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; KotlovBot/1.0)'])->get(self::PRICE_URL);
        if (! $response->successful() || ! str_starts_with($response->body(), 'PK')) {
            throw new RuntimeException('Прайс Кипера не скачался: '.self::PRICE_URL);
        }
        $path = storage_path('app/supplier-cache/kiper.xlsx');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, $response->body());

        return [$path, self::PRICE_URL];
    }

    /**
     * Columns: B article, C name, D description, F retail, G wholesale, H dealer, I stock stars, J page on kiper.by.
     * A row with one text cell is a section title («Аккумуляторные батареи промышленные AGM & GEL»).
     *
     * @return array<int, array<string, mixed>>
     */
    public function parseWorkbook(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $sheet = $reader->load($path)->getActiveSheet();
        $rows = [];
        $section = '';
        foreach ($sheet->toArray(null, true, false, false) as $i => $c) {
            $text = fn (int $col): string => trim(preg_replace('/\s+/u', ' ', (string) ($c[$col] ?? '')) ?? '');
            $filled = array_values(array_filter(array_map(fn ($v) => trim((string) $v), $c), fn (string $v): bool => $v !== ''));
            if (count($filled) === 1 && ! is_numeric($filled[0])) {
                $section = $filled[0];

                continue;
            }
            if (preg_match('/^\d{3,6}$/', $text(1)) !== 1 || $text(2) === '') {
                continue;
            }
            $stars = substr_count($text(8), '*');
            $rows[] = [
                'row' => $i + 1,
                'section' => $section,
                'article' => $text(1),
                'name' => $text(2),
                'description' => $text(3),
                'retail' => $this->money($c[5] ?? null),
                'wholesale' => $this->money($c[6] ?? null),
                'dealer' => $this->money($c[7] ?? null),
                'stars' => $stars,
                'url' => str_starts_with($text(9), 'https://www.kiper.by/') ? $text(9) : null,
                'family' => $this->family($text(2)),
                'model' => $this->modelKey($text(2)),
            ];
        }

        return $rows;
    }

    /** @return array{0: array<int, array<string, mixed>>, 1: array<string, int>} */
    public function classify(array $rows): array
    {
        $supplier = Supplier::query()->where('code', self::SUPPLIER_CODE)->first();
        $links = $supplier
            ? SupplierProduct::query()->where('supplier_id', $supplier->id)->whereNotNull('product_id')->pluck('product_id', 'supplier_article_normalized')
            : collect();
        $byModel = [];
        foreach ($this->catalogue() as $product) {
            $family = $this->family(($product->brand?->name ?? '').' '.$product->name);
            if ($family === '') {
                continue;
            }
            foreach ($this->cardModelKeys($product->name) as $key) {
                $byModel[$family][$key][] = (int) $product->id;
            }
        }

        $counts = ['rows' => count($rows), 'priced' => 0, 'matched' => 0, 'unmatched' => 0, 'ambiguous' => 0, 'no_price' => 0];
        $claims = [];
        foreach ($rows as $i => &$row) {
            $row['product_id'] = null;
            $row['match_reason'] = 'none';
            if (! $row['dealer'] && ! $row['retail']) {
                $row['match_reason'] = 'no_price';
                $counts['no_price']++;

                continue;
            }
            $counts['priced']++;
            if ($id = (int) ($links[$row['article']] ?? 0)) {
                [$row['product_id'], $row['match_reason']] = [$id, 'supplier_article'];
            } elseif ($row['family'] !== '' && $row['model'] !== '') {
                $candidates = array_values(array_unique($byModel[$row['family']][$row['model']] ?? []));
                if (count($candidates) === 1) {
                    [$row['product_id'], $row['match_reason']] = [$candidates[0], 'model_key'];
                } elseif (count($candidates) > 1) {
                    $row['match_reason'] = 'ambiguous_model';
                }
            }
            if ($row['product_id']) {
                $claims[$row['product_id']][] = $i;
            }
        }
        unset($row);
        // Two price rows on one card (e.g. «SP 12-7» and «SP 12-7 F2» against a card without the terminal):
        // neither is linked by the model alone.
        foreach ($claims as $ids) {
            if (count($ids) > 1) {
                foreach ($ids as $i) {
                    if ($rows[$i]['match_reason'] === 'model_key') {
                        [$rows[$i]['product_id'], $rows[$i]['match_reason']] = [null, 'ambiguous_card'];
                    }
                }
            }
        }
        foreach ($rows as $row) {
            if ($row['match_reason'] === 'no_price') {
                continue;
            }
            $counts[$row['product_id'] ? 'matched' : (str_starts_with($row['match_reason'], 'ambiguous') ? 'ambiguous' : 'unmatched')]++;
        }

        return [$rows, $counts];
    }

    /** Catalogue cards that can be a battery, UPS, stabilizer or surge protector of a Kiper brand. */
    private function catalogue()
    {
        return Product::query()->where('is_archived', false)->with('brand:id,name')->get(['id', 'sku', 'name', 'slug', 'brand_id', 'is_active']);
    }

    /** @return array<string, int> */
    private function applyRows(array $rows, string $source): array
    {
        $supplier = Supplier::query()->updateOrCreate(['code' => self::SUPPLIER_CODE], [
            'name' => self::SUPPLIER_NAME,
            'currency' => 'BYN',
            'currency_rate' => 1,
            'contact' => '+375 17 337-14-14, +375 29 337-14-14',
            'communication_channels' => [
                ['type' => 'phone', 'value' => '+375 17 337-14-14', 'label' => 'Офис (тел./факс)'],
                ['type' => 'phone', 'value' => '+375 29 337-14-14', 'label' => 'Офис'],
                ['type' => 'site', 'value' => 'https://www.kiper.by'],
            ],
            'notes' => 'ООО «Кипер Трэйд», УНП 191271638, г. Минск, ул. Западная, 7а. Закупка — колонка «2,5 Дилер с НДС» '
                .'(предварительно, от 1000 руб./мес. обещают заправайсовые цены). Бесплатная доставка по Минску от 300 руб. '
                .'Как правило всё в наличии на складе. Прайс: '.$source,
            'is_active' => true,
        ]);
        $sync = SupplierSync::query()->updateOrCreate(['key' => 'kiper_price'], [
            'supplier_id' => $supplier->id,
            'name' => self::SUPPLIER_NAME,
            'code' => self::SUPPLIER_CODE,
            'title' => 'Кипер Трэйд: аккумуляторы, ИБП, стабилизаторы',
            'description' => 'Дилерская цена и остаток из прайса kiper.by (price_kt.xlsx).',
            'command' => 'supplier:sync-kiper',
            'source_url' => $source,
            'is_active' => true,
            'last_run_at' => now(),
            'last_status' => 'running',
        ]);

        $stats = ['offers' => 0, 'offers_without_card' => 0, 'in_stock' => 0, 'retail_updated' => 0, 'retail_kept_other_supplier' => 0,
            'skipped' => 0, 'errors' => 0, 'stale_closed' => 0];
        $touched = [];
        $seen = [];
        foreach ($rows as $row) {
            $offerOnly = ! $row['product_id'] && $row['dealer'] && $row['retail'] && preg_match(self::CARD_SECTIONS, $row['section']) === 1;
            if ((! $row['product_id'] && ! $offerOnly) || ! $row['dealer']) {
                $stats['skipped']++;

                continue;
            }
            try {
                $product = $row['product_id'] ? Product::query()->find($row['product_id']) : null;
                if ($row['product_id'] && ! $product) {
                    $stats['skipped']++;

                    continue;
                }
                $existing = SupplierProduct::query()->where('supplier_id', $supplier->id)->where('supplier_article_normalized', $row['article'])->first();
                if ($offerOnly && $existing?->product_id) {
                    // A card was made from this offer (supplier:kiper-create): the link stays.
                    $product = Product::query()->find($existing->product_id);
                    $offerOnly = $product === null;
                }
                $inStock = $row['stars'] > 0;
                SupplierProduct::query()->updateOrCreate([
                    'supplier_id' => $supplier->id,
                    'supplier_article_normalized' => $row['article'],
                ], [
                    'supplier_sync_id' => $sync->id,
                    'product_id' => $product?->id,
                    'product_sku' => $product?->sku,
                    'supplier_article' => $row['article'],
                    'supplier_article_compact' => $row['article'],
                    'supplier_name' => $row['name'],
                    'source_url' => $row['url'] ?? $source,
                    'price' => $row['dealer'],
                    'price_byn' => $row['dealer'],
                    'currency' => 'BYN',
                    'currency_rate' => 1,
                    'in_stock' => $inStock,
                    'stock_quantity' => null,
                    'stock_status' => $inStock ? 'in_stock' : 'preorder',
                    'stock_text' => $inStock ? $this->stockText($row['stars']) : 'Под заказ',
                    'warehouse_name' => 'Кипер Трэйд, Минск',
                    'last_stock_synced_at' => now(),
                    'match_status' => $product ? 'matched' : 'unmatched',
                    'match_confidence' => $product ? ($existing?->match_confidence === 'created_from_price' ? 'created_from_price' : $row['match_reason']) : null,
                    'raw' => $row,
                    'last_synced_at' => now(),
                ]);
                $seen[] = $row['article'];
                if (! $product) {
                    $stats['offers_without_card']++;

                    continue;
                }
                if ($product->brand_id) {
                    $supplier->brands()->syncWithoutDetaching([$product->brand_id]);
                }
                if ($this->option('sync-retail-prices') && $row['retail']) {
                    $other = $product->operationalSupplierProducts()->contains(fn (SupplierProduct $item): bool => (int) $item->supplier_id !== (int) $supplier->id);
                    if ($other) {
                        $stats['retail_kept_other_supplier']++;
                    } elseif (abs((float) $product->price - $row['retail']) > 0.005 || $product->requires_price_confirmation) {
                        // The supplier retail is the confirmed price: «Цену уточняйте» goes away.
                        $product->forceFill(['price' => $row['retail'], 'requires_price_confirmation' => false])->save();
                        $stats['retail_updated']++;
                    }
                }
                $stats['offers']++;
                $stats['in_stock'] += $inStock ? 1 : 0;
                $touched[] = (int) $product->id;
            } catch (\Throwable $e) {
                $stats['errors']++;
                $this->warn($row['article'].': '.$e->getMessage());
            }
        }
        // A row gone from the price (or left without a price) is no longer an offer.
        SupplierProduct::query()->where('supplier_id', $supplier->id)->whereNotIn('supplier_article_normalized', $seen ?: ['-'])
            ->where(fn ($q) => $q->where('in_stock', true)->orWhere('stock_status', '!=', 'out_of_stock'))
            ->get()->each(function (SupplierProduct $link) use (&$touched, &$stats): void {
                $link->forceFill(['in_stock' => false, 'stock_status' => 'out_of_stock', 'stock_text' => 'Нет в прайсе Кипера', 'last_stock_synced_at' => now()])->save();
                $touched[] = (int) $link->product_id;
                $stats['stale_closed']++;
            });

        app(SupplierProductAvailabilityService::class)->refreshMany(array_values(array_unique(array_filter($touched))));
        $sync->forceFill(['last_status' => $stats['errors'] ? 'partial' : 'updated', 'last_exit_code' => $stats['errors'] ? 1 : 0, 'last_run_at' => now()])->save();

        return $stats;
    }

    private function stockText(int $stars): string
    {
        return 'В наличии ('.match (true) {
            $stars <= 1 => 'менее 4 шт.',
            $stars === 2 => 'менее 10 шт.',
            $stars === 3 => 'менее 100 шт.',
            $stars === 4 => 'менее 500 шт.',
            default => 'более 500 шт.',
        }.')';
    }

    private function audit(array $rows): void
    {
        $slugs = Product::query()->whereIn('id', array_filter(array_column($rows, 'product_id')))->pluck('slug', 'id');
        foreach ($rows as $row) {
            $id = (int) ($row['product_id'] ?? 0);
            $this->line(sprintf('audit.kiper.row=%s:%s:%s:%d:%s:%s', Str::slug(Str::limit($row['section'], 30, '')) ?: 'section', $row['article'],
                Str::slug($row['model']) ?: 'none', $id, $id ? (string) ($slugs[$id] ?? '') : '-', $row['match_reason']));
        }
    }

    /** Batteries, UPS and stabilizers in the catalogue with no supplier link at all; marked when a price row fits. */
    private function unlinked(array $rows): void
    {
        $linked = DB::table('supplier_products')->whereNotNull('product_id')->distinct()->pluck('product_id')->flip();
        $priced = [];
        foreach ($rows as $row) {
            if ($row['family'] !== '' && $row['model'] !== '' && ($row['dealer'] || $row['retail'])) {
                $priced[$row['family'].'|'.$row['model']] = $row['article'];
            }
        }
        $count = 0;
        foreach ($this->catalogue() as $product) {
            if (isset($linked[$product->id]) || preg_match(self::KINDS, $product->name) !== 1) {
                continue;
            }
            $family = $this->family(($product->brand?->name ?? '').' '.$product->name);
            $article = '';
            foreach ($this->cardModelKeys($product->name) as $key) {
                $article = $priced[$family.'|'.$key] ?? $article;
            }
            $count++;
            $this->line(sprintf('audit.kiper.unlinked=%d:%s:%s:%s:%s', $product->id, $product->slug, $product->is_active ? 'active' : 'hidden',
                $family ?: 'other', $article ?: '-'));
        }
        $this->line('metric.kiper.catalogue_unlinked='.$count);
    }

    /**
     * Model of a price row: «Аккумуляторная батарея Security Power SPL 12-65 12V/65Ah» → «SPL12-65»,
     * «CSB GP 1272 F2 12V/7.2Ah» → «GP1272», «Kiper Power Slim 1000 LCD (1000VA/600W)» → «SLIM1000».
     * Terminal types (F1, F2, I, FR) are dropped: a card names the battery, not the terminal.
     */
    public function modelKey(string $name): string
    {
        $text = mb_strtoupper($name);
        $text = preg_replace('/\(.*?\)|(?<![A-Z0-9\-])\d+(?:[.,]\d+)?\s*(?:V|В|AH|АЧ|VA|ВА|W|ВТ|MAH)\b(?:\s*\/\s*\d+(?:[.,]\d+)?\s*(?:V|В|AH|АЧ|VA|ВА|W|ВТ|MAH)\b)*/u', ' ', $text) ?? $text;
        foreach (self::BRAND_FAMILIES as $spellings) {
            foreach ($spellings as $spelling) {
                $pos = mb_strpos($text, mb_strtoupper($spelling));
                if ($pos !== false) {
                    $text = mb_substr($text, $pos + mb_strlen($spelling));
                    break 2;
                }
            }
        }
        $text = preg_replace('/\b(?:POWER|LCD|F1|F2|FR|I|T1|T2|AGM|GEL)\b/u', ' ', $text) ?? $text;
        $text = str_replace(',', '.', $text);
        $tokens = preg_split('/\s+/u', trim($text)) ?: [];
        $model = '';
        foreach ($tokens as $token) {
            if ($token === '' || preg_match('/^[A-Z0-9.\-]+$/', $token) !== 1) {
                break;
            }
            $model .= $token;
        }
        $model = str_replace('.', '', $model);

        return preg_match('/\d/', $model) === 1 && preg_match('/[A-Z]/', $model) === 1 ? $model : '';
    }

    /**
     * A card may put the model anywhere («АКБ для ИБП 65А/h (Security Power SPL 12-65)»): every brand mention and the
     * text inside brackets are read as a price name would be.
     *
     * @return list<string>
     */
    public function cardModelKeys(string $name): array
    {
        $keys = [$this->modelKey($name)];
        if (preg_match_all('/\(([^)]*)\)/u', $name, $m)) {
            foreach ($m[1] as $inside) {
                $keys[] = $this->modelKey($inside);
            }
        }

        return array_values(array_unique(array_filter($keys)));
    }

    public function family(string $text): string
    {
        $text = mb_strtolower($text);
        foreach (self::BRAND_FAMILIES as $family => $spellings) {
            foreach ($spellings as $spelling) {
                if (str_contains($text, $spelling)) {
                    return $family;
                }
            }
        }

        return '';
    }

    private function money(mixed $value): ?float
    {
        if (is_string($value)) {
            $value = str_replace([' ', "\xc2\xa0", ','], ['', '', '.'], $value);
        }

        return is_numeric($value) && (float) $value > 0 ? round((float) $value, 2) : null;
    }
}
