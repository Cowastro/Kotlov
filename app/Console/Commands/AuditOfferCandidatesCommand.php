<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\SupplierProduct;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Read-only: live cards without an operational supplier against price-list
 * offers that have no card yet (supplier_products.product_id is null).
 *
 * A pair is proposed only when brand and model agree exactly and both sides
 * are unique: one card ↔ one offer of that supplier. Nothing is written.
 */
class AuditOfferCandidatesCommand extends Command
{
    protected $signature = 'catalog:audit-offer-candidates
        {--supplier= : Only offers of this supplier code}
        {--brand= : Only cards of this brand (exact name)}
        {--limit=1500 : Most candidate lines to print}';

    protected $description = 'Propose links between live cards without a supplier and unlinked price-list offers (read-only)';

    /** Words that never tell one model from another. */
    private const NOISE = ['NEW', 'PRO', 'BYN', 'RUB', 'EUR', 'USD', 'NG', 'LPG', 'RU', 'BY', 'EU', 'X', 'MM', 'KW', 'W', 'V', 'L', 'M'];

    public function handle(): int
    {
        $brands = DB::table('brands')->get(['id', 'name'])
            ->mapWithKeys(fn ($b): array => [(int) $b->id => (string) $b->name])
            ->filter(fn (string $name): bool => mb_strlen(trim($name)) >= 2)
            ->all();
        $brandPatterns = $this->brandPatterns($brands);

        $cards = [];
        $cardKeyCount = [];
        $metrics = ['cards_without_supplier' => 0, 'cards_with_model' => 0, 'offers' => 0, 'offers_with_brand' => 0,
            'offers_with_model' => 0, 'candidates' => 0, 'ambiguous' => 0];

        Product::query()
            ->where('is_active', true)
            ->where('is_archived', false)
            ->when($this->option('brand'), function ($query, $brand): void {
                $query->whereIn('brand_id', DB::table('brands')->where('name', $brand)->pluck('id'));
            })
            ->with(['supplierProducts.supplier.latestChannelTransition', 'integrationProducts.source.supplier', 'purchasePriceSources.supplier'])
            ->orderBy('id')
            ->chunkById(250, function ($products) use (&$cards, &$cardKeyCount, &$metrics, $brands): void {
                foreach ($products as $product) {
                    if ($product->hasAssignedSupplier()) {
                        continue;
                    }
                    $metrics['cards_without_supplier']++;
                    $brandId = (int) $product->brand_id;
                    if (! isset($brands[$brandId])) {
                        continue;
                    }
                    $key = $this->modelKey((string) $product->name, $brands[$brandId]);
                    if ($key === '') {
                        continue;
                    }
                    $metrics['cards_with_model']++;
                    $index = $brandId.'|'.$key;
                    $cardKeyCount[$index] = ($cardKeyCount[$index] ?? 0) + 1;
                    $cards[$index] = ['id' => (int) $product->id, 'slug' => (string) $product->slug];
                }
            });

        $offers = [];
        SupplierProduct::query()
            ->whereNull('product_id')
            ->where(fn ($q) => $q->whereNull('stock_status')->orWhere('stock_status', '!=', 'missing_from_feed'))
            ->whereHas('supplier', fn ($q) => $q->where('is_active', true)
                ->when($this->option('supplier'), fn ($q, $code) => $q->where('code', $code)))
            ->with('supplier:id,code')
            ->orderBy('id')
            ->chunkById(500, function ($items) use (&$offers, &$metrics, $brandPatterns, $brands): void {
                foreach ($items as $offer) {
                    $metrics['offers']++;
                    $name = (string) $offer->supplier_name;
                    $raw = is_array($offer->raw) ? $offer->raw : [];
                    $brandId = $this->offerBrand($name.' '.(string) ($raw['brand'] ?? ''), $brandPatterns);
                    if ($brandId === null) {
                        continue;
                    }
                    $metrics['offers_with_brand']++;
                    $key = $this->modelKey($name, $brands[$brandId]);
                    if ($key === '') {
                        continue;
                    }
                    $metrics['offers_with_model']++;
                    $offers[(string) $offer->supplier->code][$brandId.'|'.$key][] = $offer;
                }
            });

        $lines = [];
        $bySupplier = [];
        foreach ($offers as $code => $keys) {
            foreach ($keys as $index => $items) {
                if (! isset($cards[$index])) {
                    continue;
                }
                if (count($items) > 1 || $cardKeyCount[$index] > 1) {
                    $metrics['ambiguous']++;
                    continue;
                }
                $offer = $items[0];
                $metrics['candidates']++;
                $bySupplier[$code] = ($bySupplier[$code] ?? 0) + 1;
                $lines[] = sprintf('audit.offer_candidate=%s:%d:%d:%s:%s:%d',
                    $code, (int) $offer->id, $cards[$index]['id'], $cards[$index]['slug'] ?: 'none',
                    Str::limit(Str::slug((string) $offer->supplier_name), 90, '') ?: 'none',
                    (int) round((float) ($offer->price_byn ?? $offer->price ?? 0)));
            }
        }

        foreach ($metrics as $name => $value) {
            $this->line("metric.offer_candidates.{$name}={$value}");
        }
        ksort($bySupplier);
        foreach ($bySupplier as $code => $count) {
            $this->line("metric.offer_candidates.supplier_{$code}={$count}");
        }
        foreach (array_slice($lines, 0, max(1, (int) $this->option('limit'))) as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }

    /**
     * Brand-free model key: the Latin/digit tokens of the name, in order,
     * once the brand is removed. A key needs at least one digit.
     */
    public function modelKey(string $name, string $brand): string
    {
        $text = mb_strtoupper(Str::ascii(preg_replace('/[А-Яа-яЁё]+/u', ' ', $name) ?? $name));
        $brandText = mb_strtoupper(Str::ascii($brand));
        if (preg_match('/[A-Z]/', $brandText) === 1) {
            $text = str_replace($brandText, ' ', $text);
        }
        // Joined codes: "24 FF" and "24FF" stay apart, "GENUS-ONE" → GENUS ONE.
        $text = preg_replace('/(?<=\d)[.,](?=\d)/', 'D', $text) ?? $text;
        preg_match_all('/[A-Z0-9]+/', $text, $match);
        $tokens = array_values(array_filter($match[0], fn (string $t): bool => ! in_array($t, self::NOISE, true)));
        if ($tokens === [] || preg_match('/\d/', implode('', $tokens)) !== 1) {
            return '';
        }

        return implode(' ', $tokens);
    }

    /** @param array<int, string> $brands @return array<int, string> */
    private function brandPatterns(array $brands): array
    {
        uasort($brands, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $patterns = [];
        foreach ($brands as $id => $name) {
            $patterns[$id] = '/(?<![\p{L}\p{N}])'.preg_quote(mb_strtolower(trim($name)), '/').'(?![\p{L}\p{N}])/u';
        }

        return $patterns;
    }

    /** @param array<int, string> $patterns */
    private function offerBrand(string $text, array $patterns): ?int
    {
        $text = mb_strtolower($text);
        foreach ($patterns as $id => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return $id;
            }
        }

        return null;
    }
}
