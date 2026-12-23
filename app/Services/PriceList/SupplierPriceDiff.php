<?php

namespace App\Services\PriceList;

use App\Services\Pricing\CurrencyPriceConverter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Full read-only diff of one staged supplier price version (supplier_price_imports + items)
 * against the supplier's current offers (supplier_products), the previous staged version
 * and the retail prices the legacy prices:update would overwrite.
 *
 * Only SELECT queries. Nothing is staged, matched, applied, published or sent.
 * A row missing from the file is reported as absent, never as zero stock.
 * Quantities are compared only when both sides hold a recorded number; a flag never becomes a quantity.
 */
final class SupplierPriceDiff
{
    public const SCHEMA_VERSION = 1;

    private const CATEGORIES = ['new', 'price_changed', 'stock_changed', 'quantity_changed', 'quantity_not_comparable', 'unchanged', 'absent_in_file', 'price_jump', 'currency_mismatch',
        'non_positive_price', 'duplicate_article', 'unmatched', 'name_only_match', 'link_conflict', 'retail_would_change'];

    /** Supplier syncs write these markers when they zero a row that left the feed: that zero is not the supplier's number. */
    private const ABSENCE_STOCK_STATUS = 'missing_from_feed';

    private const ABSENCE_STOCK_TEXT = 'Нет в файле поставщика';

    private const BLOCKING = ['import_failed', 'import_not_ready', 'empty_version', 'staging_incomplete', 'partial_file', 'mixed_currency',
        'concurrent_imports', 'baseline_changed_after_staging', 'non_positive_prices', 'link_conflicts', 'currency_mismatch', 'duplicate_article_conflicts'];

    /**
     * @param  array{import_id?: int|null, previous_id?: int|null, jump_percent?: float, partial_percent?: float, limit?: int}  $options
     */
    public function run(string $supplierCode, array $options = []): array
    {
        $jump = (float) ($options['jump_percent'] ?? 50);
        $partial = (float) ($options['partial_percent'] ?? 50);
        $limit = (int) ($options['limit'] ?? 100);
        if ($jump <= 0 || $jump > 1000 || $partial <= 0 || $partial > 100 || $limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('jump-percent: 0–1000, partial-percent: 0–100, limit: 1–1000.');
        }

        $supplier = DB::table('suppliers')->where('code', $supplierCode)->first(['id', 'code', 'currency', 'currency_rate']);
        if (! $supplier) {
            throw new InvalidArgumentException('Supplier not found.');
        }
        $imports = DB::table('supplier_price_imports')->where('supplier_id', $supplier->id);
        $import = isset($options['import_id'])
            ? (clone $imports)->where('id', $options['import_id'])->first(self::IMPORT_COLUMNS)
            : (clone $imports)->orderByDesc('id')->first(self::IMPORT_COLUMNS);
        if (! $import) {
            throw new InvalidArgumentException('Import not found for this supplier.');
        }
        $previous = isset($options['previous_id'])
            ? (clone $imports)->where('id', $options['previous_id'])->where('id', '<', $import->id)->first(self::IMPORT_COLUMNS)
            : (clone $imports)->where('id', '<', $import->id)->where('status', '<>', 'failed')->orderByDesc('id')->first(self::IMPORT_COLUMNS);
        if (isset($options['previous_id']) && ! $previous) {
            throw new InvalidArgumentException('Previous import must be an earlier import of the same supplier.');
        }

        $rows = $this->stagedRows($import->id);
        $previousRows = $previous ? $this->stagedRows($previous->id) : collect();
        $current = DB::table('supplier_products')->where('supplier_id', $supplier->id)->orderBy('id')
            ->get(['id', 'supplier_article', 'product_id', 'price', 'currency', 'currency_rate', 'price_byn', 'in_stock', 'stock_quantity', 'stock_status', 'stock_text', 'last_synced_at', 'updated_at'])
            ->keyBy(fn ($r) => trim((string) $r->supplier_article));
        $retail = DB::table('products')->whereIn('id', $rows->pluck('product_id')->filter()->unique()->values())->orderBy('id')
            ->get(['id', 'price'])->keyBy('id');

        $supplierCurrency = CurrencyPriceConverter::normalizeCurrency($supplier->currency);
        $buckets = array_fill_keys(self::CATEGORIES, []);
        $byArticle = $rows->groupBy(fn ($r) => trim((string) $r->article));
        $conflictingDuplicates = 0;
        foreach ($byArticle as $article => $group) {
            $row = $group->first();
            $staged = $this->staged($row, $supplierCurrency, $supplier->currency_rate);
            $offer = $current[$article] ?? null;
            $now = $offer ? $this->current($offer) : null;
            $quantity = $this->quantity($now, $staged);
            $entry = ['article' => (string) $article, 'name' => (string) $row->name, 'item_id' => $row->id, 'product_id' => $row->product_id,
                'match_status' => $row->match_status, 'match_method' => $row->match_method, 'staged' => $staged, 'current' => $now, 'quantity' => $quantity];
            if ($group->count() > 1) {
                $prices = $group->map(fn ($r) => number_format((float) $r->price, 2, '.', '').'|'.((int) (bool) $r->in_stock).'|'.($r->stock_qty ?? 'n'))->unique()->sort()->values()->all();
                $conflictingDuplicates += count($prices) > 1 ? 1 : 0;
                $buckets['duplicate_article'][] = $entry + ['rows' => $group->count(), 'conflicting_values' => count($prices) > 1];
            }
            if ((float) $row->price <= 0 || ($staged['price_byn'] !== null && $staged['price_byn'] <= 0)) {
                $buckets['non_positive_price'][] = $entry;
            }
            if ($row->match_status !== 'matched' || ! $row->product_id) {
                $buckets['unmatched'][] = $entry;
            } elseif ($row->match_method === 'name') {
                $buckets['name_only_match'][] = $entry;
            }
            if ($offer && $offer->product_id && $row->product_id && (int) $offer->product_id !== (int) $row->product_id) {
                $buckets['link_conflict'][] = $entry;
            }
            if ($row->product_id && isset($retail[$row->product_id]) && $staged['price_byn'] !== null
                && abs((float) $retail[$row->product_id]->price - $staged['price_byn']) >= 0.01) {
                $buckets['retail_would_change'][] = $entry + ['retail_price_byn' => (float) $retail[$row->product_id]->price];
            }
            if (! $offer) {
                $buckets['new'][] = $entry;

                continue;
            }
            $delta = $this->delta($staged, $now);
            if ($delta === null) {
                $buckets['currency_mismatch'][] = $entry;
            } elseif (abs($delta['amount']) >= 0.01) {
                $buckets['price_changed'][] = $entry + ['delta' => $delta];
                if ($delta['percent'] === null || abs($delta['percent']) >= $jump) {
                    $buckets['price_jump'][] = $entry + ['delta' => $delta];
                }
            }
            if ($now['in_stock'] !== $staged['in_stock']) {
                $buckets['stock_changed'][] = $entry;
            }
            if ($quantity['comparable'] && $quantity['change'] !== 0) {
                $buckets['quantity_changed'][] = $entry;
            } elseif (! $quantity['comparable'] && $quantity['unavailable_reason'] !== 'not_recorded_on_either_side') {
                $buckets['quantity_not_comparable'][] = $entry;
            }
            $sameQuantity = $quantity['comparable'] ? $quantity['change'] === 0 : $quantity['unavailable_reason'] === 'not_recorded_on_either_side';
            if ($delta !== null && abs($delta['amount']) < 0.01 && $now['in_stock'] === $staged['in_stock'] && $sameQuantity) {
                $buckets['unchanged'][] = $entry;
            }
        }
        foreach ($current as $article => $offer) {
            if (! $byArticle->has($article)) {
                $now = $this->current($offer);
                $buckets['absent_in_file'][] = ['article' => (string) $article, 'product_id' => $offer->product_id, 'current' => $now,
                    'quantity' => $this->quantity($now, null), 'meaning' => 'absent_from_this_version_not_zero_stock'];
            }
        }

        $staged = $rows->count();
        $coverage = $this->coverage($byArticle->keys(), $current, $previousRows, $partial);
        $hash = $this->contentHash($rows);
        $previousHash = $previous ? $this->contentHash($previousRows) : null;
        $concurrent = (clone $imports)->where('id', '<>', $import->id)->whereIn('status', ['pending', 'processing'])->orderBy('id')->pluck('id')->all();
        $changedAfter = $import->created_at ? $current->filter(fn ($o) => $o->updated_at && $o->updated_at > $import->created_at)->count() : 0;
        $currencies = $rows->countBy(fn ($r) => CurrencyPriceConverter::normalizeCurrency($r->currency ?: $supplierCurrency))->sortKeys()->all();
        $rates = $rows->map(fn ($r) => round((float) $r->currency_rate, 4))->unique()->sort()->values()->all();

        $flags = array_keys(array_filter([
            'import_failed' => $import->status === 'failed',
            'import_not_ready' => $import->status === 'processing',
            'empty_version' => $staged === 0,
            'staging_incomplete' => (int) $import->total_rows !== $staged,
            'partial_file' => $staged > 0 && $coverage['below_threshold'] === true,
            'coverage_unavailable' => $coverage['percent'] === null,
            'same_content_as_previous' => $previousRows->isNotEmpty() && $hash === $previousHash,
            'mixed_currency' => count($currencies) > 1,
            'mixed_rate' => count($rates) > 1,
            'concurrent_imports' => $concurrent !== [],
            'baseline_changed_after_staging' => $changedAfter > 0,
            'retail_overwrite_risk' => $buckets['retail_would_change'] !== [],
            'quantity_changes' => $buckets['quantity_changed'] !== [],
            'quantity_not_comparable' => $buckets['quantity_not_comparable'] !== [],
            'unmatched_rows' => $buckets['unmatched'] !== [],
            'name_only_matches' => $buckets['name_only_match'] !== [],
            'price_jumps' => $buckets['price_jump'] !== [],
            'non_positive_prices' => $buckets['non_positive_price'] !== [],
            'duplicate_articles' => $buckets['duplicate_article'] !== [],
            'duplicate_article_conflicts' => $conflictingDuplicates > 0,
            'link_conflicts' => $buckets['link_conflict'] !== [],
            'currency_mismatch' => $buckets['currency_mismatch'] !== [],
        ]));
        $blocking = array_values(array_intersect($flags, self::BLOCKING));

        $details = [];
        foreach ($buckets as $name => $entries) {
            usort($entries, fn ($a, $b) => [$a['article'], $a['item_id'] ?? 0] <=> [$b['article'], $b['item_id'] ?? 0]);
            $details[$name] = ['total' => count($entries), 'truncated' => count($entries) > $limit, 'rows' => array_slice($entries, 0, $limit)];
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'read_only' => true,
            'supplier' => ['id' => $supplier->id, 'code' => $supplier->code, 'currency' => $supplierCurrency],
            'version' => ['import_id' => $import->id, 'status' => $import->status, 'filename' => $import->filename, 'imported_at' => $import->imported_at,
                'created_at' => $import->created_at, 'declared_rows' => (int) $import->total_rows, 'staged_rows' => $staged,
                'distinct_articles' => $byArticle->count(), 'rows_with_quantity' => $rows->whereNotNull('stock_qty')->count(), 'content_sha256' => $hash, 'currencies' => $currencies, 'rates' => $rates],
            'baseline' => ['current_offers' => $current->count(), 'previous_import_id' => $previous?->id, 'previous_staged_rows' => $previousRows->count(),
                'previous_content_sha256' => $previousHash, 'concurrent_import_ids' => $concurrent, 'offers_changed_after_staging' => $changedAfter],
            'coverage' => $coverage,
            'thresholds' => ['jump_percent' => $jump, 'partial_percent' => $partial, 'detail_limit_per_category' => $limit],
            'counts' => array_map('count', $buckets),
            'flags' => $flags,
            // Diff never approves anything: «review_required» is the best possible outcome.
            'apply_readiness' => $blocking === [] ? 'review_required' : 'blocked',
            'blocking_flags' => $blocking,
            'not_recorded_in_staging' => ['file_bytes_hash', 'unit_of_measure', 'vat_included', 'pack_size'],
            'details' => $details,
        ];
    }

    /**
     * Share of the available base found in the version, by unique articles. Duplicate rows and articles
     * the base does not know do not raise it. Base: current offers (except those already zeroed for leaving
     * the feed), or the previous version when there are no offers. A threshold is a signal, not proof of completeness.
     */
    private function coverage(Collection $versionArticles, Collection $current, Collection $previousRows, float $threshold): array
    {
        $version = $versionArticles->map(fn ($a) => (string) $a)->filter(fn ($a) => $a !== '')->unique();
        $offers = $current->filter(fn ($o) => $this->currentQuantityState($o) !== 'derived_from_absence')->keys()->map(fn ($a) => (string) $a)->filter(fn ($a) => $a !== '');
        [$source, $base] = $offers->isNotEmpty()
            ? ['current_offers', $offers]
            : ($previousRows->isNotEmpty() ? ['previous_version', $previousRows->map(fn ($r) => trim((string) $r->article))->filter(fn ($a) => $a !== '')->unique()] : [null, collect()]);
        $covered = $base->intersect($version)->count();
        $percent = $base->isEmpty() ? null : round($covered / $base->count() * 100, 2);

        return ['base_source' => $source, 'base_unique_articles' => $base->count(), 'base_excluded_zeroed_for_absence' => $current->count() - $offers->count(),
            'version_unique_articles' => $version->count(), 'covered_base_articles' => $covered, 'version_articles_not_in_base' => $version->diff($base)->count(),
            'percent' => $percent, 'threshold_percent' => $threshold, 'below_threshold' => $percent === null ? null : $percent < $threshold,
            'note' => 'threshold_is_a_signal_not_proof_of_completeness'];
    }

    private const IMPORT_COLUMNS = ['id', 'supplier_id', 'filename', 'total_rows', 'status', 'imported_at', 'created_at'];

    private function stagedRows(int $importId): Collection
    {
        return DB::table('supplier_price_items')->where('import_id', $importId)->orderBy('id')
            ->get(['id', 'article', 'name', 'price', 'currency', 'currency_rate', 'price_byn', 'in_stock', 'stock_qty', 'product_id', 'match_status', 'match_method']);
    }

    private function staged(object $row, string $supplierCurrency, mixed $supplierRate): array
    {
        $currency = CurrencyPriceConverter::normalizeCurrency($row->currency ?: $supplierCurrency);
        $rate = (float) $row->currency_rate > 0 ? (float) $row->currency_rate : CurrencyPriceConverter::rateFor($currency, $supplierRate);
        $byn = $row->price_byn !== null ? (float) $row->price_byn : CurrencyPriceConverter::convertToByn($row->price, $currency, $rate);

        return ['price' => (float) $row->price, 'currency' => $currency, 'rate' => $rate, 'price_byn' => $byn,
            'in_stock' => (bool) $row->in_stock, 'stock_qty' => $row->stock_qty === null ? null : (int) $row->stock_qty];
    }

    private function current(object $offer): array
    {
        return ['price' => $offer->price === null ? null : (float) $offer->price, 'currency' => CurrencyPriceConverter::normalizeCurrency($offer->currency),
            'rate' => (float) $offer->currency_rate, 'price_byn' => $offer->price_byn === null ? null : (float) $offer->price_byn,
            'in_stock' => (bool) $offer->in_stock, 'stock_quantity' => $offer->stock_quantity === null ? null : (int) $offer->stock_quantity,
            'stock_quantity_state' => $this->currentQuantityState($offer), 'last_synced_at' => $offer->last_synced_at];
    }

    private function currentQuantityState(object $offer): string
    {
        if ($offer->stock_status === self::ABSENCE_STOCK_STATUS || $offer->stock_text === self::ABSENCE_STOCK_TEXT) {
            return 'derived_from_absence';
        }

        return $offer->stock_quantity === null ? 'not_recorded' : 'recorded';
    }

    /**
     * Old/new quantity only from recorded numbers (an explicit 0 included). A side without a recorded number
     * (null, a zero written because the row left the feed, no offer, or no row in the file) is shown as null.
     */
    private function quantity(?array $current, ?array $staged): array
    {
        $old = $current === null ? 'no_current_offer' : $current['stock_quantity_state'];
        $new = $staged === null ? 'absent_from_file' : ($staged['stock_qty'] === null ? 'not_recorded' : 'recorded');
        $oldValue = $old === 'recorded' ? $current['stock_quantity'] : null;
        $newValue = $new === 'recorded' ? $staged['stock_qty'] : null;
        $comparable = $oldValue !== null && $newValue !== null;
        $reason = match (true) {
            $comparable => null,
            $old === 'not_recorded' && $new === 'not_recorded' => 'not_recorded_on_either_side',
            $new === 'absent_from_file' => 'absent_from_file',
            $old === 'no_current_offer' => 'no_current_offer',
            $old === 'derived_from_absence' => 'current_zero_written_for_absence',
            $old === 'not_recorded' => 'current_quantity_not_recorded',
            default => 'staged_quantity_not_recorded',
        };

        return ['old' => $oldValue, 'new' => $newValue, 'change' => $comparable ? $newValue - $oldValue : null, 'comparable' => $comparable,
            'old_state' => $old, 'new_state' => $new, 'unavailable_reason' => $reason];
    }

    /** Compares in the source currency only; a currency change is not comparable here. */
    private function delta(array $staged, array $current): ?array
    {
        if ($current['price'] === null) {
            return ['amount' => $staged['price'], 'percent' => null, 'basis' => 'no_current_price', 'currency' => $staged['currency']];
        }
        if ($staged['currency'] !== $current['currency']) {
            return null;
        }
        $old = $current['price'];

        return ['amount' => round($staged['price'] - $old, 2), 'percent' => $old > 0 ? round(($staged['price'] - $old) / $old * 100, 2) : null,
            'basis' => 'source_currency', 'currency' => $staged['currency']];
    }

    private function contentHash(Collection $rows): string
    {
        return hash('sha256', $rows->map(fn ($r) => json_encode([trim((string) $r->article), number_format((float) $r->price, 2, '.', ''), (string) $r->currency,
            number_format((float) $r->currency_rate, 4, '.', ''), (bool) $r->in_stock, $r->stock_qty === null ? null : (int) $r->stock_qty]))
            ->sort()->values()->implode("\n"));
    }
}
