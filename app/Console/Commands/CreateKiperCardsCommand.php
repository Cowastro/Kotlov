<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\ProductSourceEnricher;
use App\Services\SupplierProductAvailabilityService;
use App\Services\Suppliers\KiperCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cards for the batteries and UPS of «Кипер Трэйд» no card of ours carries: the name of the price, the Kiper retail
 * price, the photos, description and «Характеристики» of the item page on kiper.by, the text written from them. All go
 * to «Источники бесперебойного питания». A card is never made where a card of the same brand has the same model; an
 * offer without a page or without a retail price is skipped. A card without a photo stays hidden.
 *
 *   php artisan supplier:kiper-create                        # plan
 *   php artisan supplier:kiper-create --only=7745,8930       # plan for these articles
 *   php artisan supplier:kiper-create --limit=20 --apply     # create and fill
 */
class CreateKiperCardsCommand extends Command
{
    protected $signature = 'supplier:kiper-create
        {--only= : Comma-separated Kiper articles}
        {--limit=0 : At most this many cards}
        {--page=* : ARTICLE=URL — the item page on kiper.by when the price links a wrong one}
        {--apply : Create, link and fill the cards}';

    protected $description = 'Create cards for Kiper batteries and UPS with the photos and specs of kiper.by';

    public const CATEGORY_SLUG = 'istochniki-besperebojnogo-pitaniya';

    /** Brand family of the price => brand name of the card. */
    private const BRANDS = ['g_energy' => 'G-energy', 'security_power' => 'Security Power', 'csb' => 'CSB', 'kiper' => 'Kiper', 'trojan' => 'Trojan', 'yuasa' => 'Yuasa'];

    public function handle(KiperCatalog $catalog, ProductSourceEnricher $enricher, SyncKiperCommand $sync): int
    {
        $supplier = Supplier::query()->where('code', SyncKiperCommand::SUPPLIER_CODE)->first();
        $categoryId = DB::table('categories')->where('slug', self::CATEGORY_SLUG)->value('id');
        if (! $supplier || ! $categoryId) {
            $this->line('metric.kiper_create.supplier='.(int) (bool) $supplier);
            $this->line('metric.kiper_create.category='.(int) (bool) $categoryId);

            return self::FAILURE;
        }
        // Models already carried by a card of the brand (any card, hidden ones too).
        $existing = [];
        foreach (Product::query()->where('is_archived', false)->with('brand:id,name')->get(['id', 'name', 'brand_id']) as $product) {
            $family = $sync->family(($product->brand?->name ?? '').' '.$product->name);
            foreach ($family !== '' ? $sync->cardModelKeys($product->name) : [] as $key) {
                $existing[$family.'|'.$key] = (int) $product->id;
            }
        }
        $only = array_filter(array_map('trim', explode(',', (string) $this->option('only'))));
        $pages = [];
        foreach ((array) $this->option('page') as $pair) {
            [$code, $url] = array_pad(explode('=', (string) $pair, 2), 2, '');
            if (preg_match('/^\d+$/', $code) === 1 && str_starts_with($url, 'https://www.kiper.by/catalog/')) {
                $pages[$code] = $url;
            }
        }
        $offers = SupplierProduct::query()->where('supplier_id', $supplier->id)->whereNull('product_id')
            ->where('stock_status', '!=', 'out_of_stock')
            ->when($only !== [], fn ($q) => $q->whereIn('supplier_article_normalized', $only))
            ->orderBy('id')->get();

        $stats = ['offers' => $offers->count(), 'planned' => 0, 'card_exists' => 0, 'no_price' => 0, 'no_brand' => 0, 'no_page' => 0,
            'created' => 0, 'with_photo' => 0, 'errors' => 0];
        $limit = (int) $this->option('limit');
        foreach ($offers as $offer) {
            $raw = (array) $offer->raw;
            $article = (string) $offer->supplier_article;
            // The family and model of the current rules (an offer saved before a brand was added has none).
            $family = $sync->family((string) $offer->supplier_name);
            $model = $sync->modelKey((string) $offer->supplier_name);
            $url = $pages[$article] ?? (string) $offer->source_url;
            if ($model !== '' && isset($existing[$family.'|'.$model])) {
                $stats['card_exists']++;
                $this->line(sprintf('audit.kiper_create.card_exists=%s:%d', $article, $existing[$family.'|'.$model]));

                continue;
            }
            if ((float) ($raw['retail'] ?? 0) <= 0) {
                $stats['no_price']++;
                $this->line('audit.kiper_create.no_price='.$article);

                continue;
            }
            if (! isset(self::BRANDS[$family])) {
                $stats['no_brand']++;
                $this->line('audit.kiper_create.no_brand='.$article);

                continue;
            }
            if (! str_starts_with($url, 'https://www.kiper.by/catalog/')) {
                $stats['no_page']++;
                $this->line('audit.kiper_create.no_page='.$article);

                continue;
            }
            $stats['planned']++;
            $this->line(sprintf('audit.kiper_create.offer=%s:%s:%s', $article, $family, Str::slug($model) ?: 'none'));
            if (! $this->option('apply') || ($limit > 0 && $stats['created'] >= $limit)) {
                continue;
            }
            try {
                $page = $catalog->page($url);
                $product = $this->createCard($offer, (int) $categoryId, $this->brandId(self::BRANDS[$family]), $page, $url);
                if ($model !== '') {
                    $existing[$family.'|'.$model] = (int) $product->id;
                }
                $stats['created']++;
                $specs = collect($page['specs'])->map(fn ($v, $k) => ['key' => (string) $k, 'value' => (string) $v])->values()->all();
                $enricher->enrichFromParsed($product, $url, [
                    'images' => [],
                    'specs' => $specs,
                    'description' => trim($product->name.". \n".$page['description']),
                ], [
                    'verified_images' => $page['images'], 'update_images' => $page['images'] !== [], 'update_specs' => true, 'replace_specs' => true,
                    'update_content' => true, 'min_specs_for_ai' => 2, 'update_service' => false, 'update_documents' => false, 'update_video' => false,
                ]);
                $product->refresh();
                if ($product->imagePaths() !== []) {
                    $product->forceFill(['is_active' => true, 'created_via' => null])->save();
                    $stats['with_photo']++;
                }
                app(SupplierProductAvailabilityService::class)->refreshMany([$product->id]);
                $this->line(sprintf('audit.kiper_create.created=%s:%d:%s:%d', $article, $product->id, $product->slug, count($product->imagePaths())));
            } catch (\Throwable $e) {
                $stats['errors']++;
                $this->warn($article.': '.$e->getMessage());
            }
        }
        foreach ($stats as $k => $v) {
            $this->line("metric.kiper_create.{$k}={$v}");
        }

        return $stats['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @param array{title:string,images:list<string>,preview:string,description:string,specs:array<string,string>} $page */
    private function createCard(SupplierProduct $offer, int $categoryId, int $brandId, array $page, string $url): Product
    {
        $raw = (array) $offer->raw;
        $title = trim((string) $offer->supplier_name);
        $sku = 'KIPER-'.$offer->supplier_article;
        $short = $page['preview'] !== '' && ! str_contains($page['preview'], $title) ? $page['preview'] : ($raw['description'] ?? '');
        $short = Str::limit(trim($title.'. '.trim((string) $short, ' .')), 250, '…');
        $product = Product::query()->create([
            'category_id' => $categoryId,
            'brand_id' => $brandId,
            'name' => $title,
            'h1' => $title,
            'slug' => $this->uniqueSlug($title),
            'sku' => $sku,
            'price' => (float) $raw['retail'],
            'currency' => 'BYN',
            'short_description' => $short,
            'images' => [],
            'specs' => [],
            'unit' => 'шт',
            'is_active' => false,
            'created_via' => Product::CREATED_VIA_AWAITING_PHOTOS,
            'is_archived' => false,
            'is_new' => true,
            'requires_price_confirmation' => false,
            'availability_status' => Product::AVAILABILITY_CHECK,
            'content_source_url' => $url,
            'meta_title' => Str::limit($title, 60, '').' купить в %city%',
            'meta_description' => Str::limit($title.' — цена, наличие и доставка по Беларуси.', 175, ''),
        ]);
        $offer->forceFill(['product_id' => $product->id, 'product_sku' => $sku, 'match_status' => 'matched', 'match_confidence' => 'created_from_price'])->save();

        return $product;
    }

    private function brandId(string $name): int
    {
        $brand = Brand::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first()
            ?? Brand::query()->create(['name' => $name, 'slug' => $this->uniqueBrandSlug($name), 'h1' => $name, 'is_active' => true]);

        return (int) $brand->id;
    }

    private function uniqueBrandSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'brand';
        $slug = $base;
        for ($i = 2; Brand::query()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'product';
        $slug = $base;
        for ($i = 2; Product::query()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }
}
