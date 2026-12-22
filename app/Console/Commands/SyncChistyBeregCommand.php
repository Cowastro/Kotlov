<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\SupplierSync;
use App\Models\SupplierSyncRun;
use App\Services\Pricing\SupplierRetailPrice;
use App\Services\SupplierProductAvailabilityService;
use App\Services\Suppliers\ChistyBeregPriceList;
use App\Services\SupplierSyncJournalRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Чистый берег (bereg.by): stock and prices sent every morning as xls, uploaded on the supplier page.
 * Every row is kept as a supplier offer (article = the supplier's 8-digit code); a row is linked to a
 * card only by a sure key — its earlier link, the manufacturer code (as a card SKU or another supplier's
 * article) or the exact name — and only within the same brand. The rest wait for manual linking.
 * The card price is the minimum РРЦ over the card's suppliers in stock or on order (SupplierRetailPrice); where a
 * supplier gives no margin (РРЦ equals опт) its market price from supplier:chisty-bereg-market-prices counts instead.
 * The import never lifts «requires price confirmation»: a held card keeps its price and gets a proposal.
 *
 *   php artisan supplier:sync-chisty-bereg                 # dry run on the last uploaded file
 *   php artisan supplier:sync-chisty-bereg --apply
 *   php artisan supplier:sync-chisty-bereg --apply --if-new   # scheduler, once daily
 */
class SyncChistyBeregCommand extends Command
{
    protected $signature = 'supplier:sync-chisty-bereg
        {--file= : An xls instead of the last uploaded one}
        {--if-new : Only when the file differs (SHA-256) from the last fully successful application (the scheduler checks daily at 09:00 Minsk time)}
        {--apply : Write offers, links, prices and stock}
        {--strict-numbers : Reject the whole file before any write when a required number cell is empty (mail import)}';

    protected $description = 'Sync stock and prices of Чистый берег from the daily xls';

    public const SUPPLIER_CODE = 'chisty_bereg';

    private const SUPPLIER_NAME = 'Чистый берег';

    public const COMMAND = 'supplier:sync-chisty-bereg';

    public const APPLY_LOCK = 'supplier:sync-chisty-bereg:apply';

    /** Completeness of an automatic file against the confirmed previous snapshot (see incompleteReason). */
    public const MIN_ROWS_RATIO = 0.94;

    public const MAX_VANISHED_SHARE = 0.06;

    public function handle(): int
    {
        // One applying run at a time, also for a manual run next to the scheduled one.
        $lock = $this->option('apply') ? Cache::lock(self::APPLY_LOCK, 3 * 3600) : null;
        if ($lock && ! $lock->get()) {
            app(SupplierSyncJournalRecorder::class)->skip(self::COMMAND, 'Идёт другой прогон применения');
            $this->line('metric.chisty_bereg.locked=1');

            return self::SUCCESS;
        }
        $reserved = $copy = null;
        $journal = app(SupplierSyncJournalRecorder::class);
        $code = self::FAILURE;
        try {
            return $code = $this->applyOnce($journal, $reserved, $copy);
        } finally {
            foreach ([$copy, $reserved] as $temporary) {
                if ($temporary && is_file($temporary)) {
                    @unlink($temporary);
                }
            }
            // The outcome is in the journal BEFORE the lock is released: a run waiting for the lock
            // (the mail job or the 09:00 schedule) must already see «applied» for these bytes, not a
            // «running» row that proves nothing. The later finish of `php artisan` is then a no-op.
            if ($lock) {
                $journal->finish(self::COMMAND, $code);
            }
            $lock?->release();
        }
    }

    private function applyOnce(SupplierSyncJournalRecorder $journal, ?string &$reserved, ?string &$copy): int
    {
        $path = (string) ($this->option('file') ?: ChistyBeregPriceList::storedPath());
        if ($path === '' || ! is_file($path)) {
            return $this->noFile();
        }
        // An immutable copy: a file uploaded meanwhile changes neither the import nor its recorded hash.
        // tempnam() creates the reserved name itself; the copy with the extension is a second file — both are removed.
        $bytes = (string) file_get_contents($path);
        $sha = hash('sha256', $bytes);
        $reserved = tempnam(sys_get_temp_dir(), 'bereg');
        $copy = $reserved.'.'.(strtolower(pathinfo($path, PATHINFO_EXTENSION)) ?: 'xls');
        file_put_contents($copy, $bytes);
        // The date the supplier's system produced the price, from the workbook itself — not the upload time.
        $priceDate = ChistyBeregPriceList::priceDate($copy);
        $this->line('metric.chisty_bereg.price_date='.($priceDate ? $priceDate->setTimezone('Europe/Minsk')->format('Y-m-d\TH:i') : 'unknown'));
        if ($this->option('if-new') && ($reason = $this->ifNewSkipReason($sha, $priceDate)) !== null) {
            $journal->annotate(self::COMMAND, ['price_date' => $priceDate?->toIso8601String(), 'source_sha256' => $sha]);
            $journal->skip(self::COMMAND, $reason);
            $this->line('metric.chisty_bereg.new_file=0');
            $this->line('Пропуск: '.$reason);

            return self::SUCCESS;
        }
        if ($this->option('apply')) {
            $journal->attachSource(self::COMMAND, $copy, basename($path));
            $journal->annotate(self::COMMAND, ['price_date' => $priceDate?->toIso8601String()]);
        }
        $this->line('metric.chisty_bereg.sha256='.$sha);

        return $this->importFile($copy, $sha);
    }

    /** Why the scheduled run must not apply this file automatically; null when it should be applied. */
    private function ifNewSkipReason(string $sha, ?CarbonImmutable $priceDate): ?string
    {
        if (! $priceDate) {
            return 'Дата прайса в файле не определена — автоматически не применяется';
        }
        $applied = self::appliedPriceDate();
        if (! $applied) {
            // Without a proven date of what the offers hold, an older file could overwrite newer stock.
            return 'Дата последнего применения не подтверждена журналом — автоматически не применяется. '
                .'Нужно разовое подтверждение оператором: supplier:sync-chisty-bereg --apply --file=<проверенный оригинал>';
        }
        if ($priceDate->lt($applied)) {
            $at = fn (CarbonImmutable $date) => $date->setTimezone('Europe/Minsk')->format('d.m.Y H:i');

            return 'Файл старше применённого: прайс от '.$at($priceDate).', применён прайс от '.$at($applied);
        }

        return $sha === self::lastAppliedSha256() ? 'Этот файл уже применён' : null;
    }

    /**
     * The proven price date of the stock the offers hold: the latest fully successful run that provably
     * applied (context.apply === true, success, exit code 0), with its price date recorded in the context
     * or readable from the source the journal archived for it. Older journal rows without the apply mark
     * prove nothing (a dry run looks the same), and neither does a run whose source cannot be read: null.
     */
    public static function appliedPriceDate(): ?CarbonImmutable
    {
        $current = app(SupplierSyncJournalRecorder::class)->activeRunId(self::COMMAND);
        $run = SupplierSyncRun::query()->where('command', self::COMMAND)->where('status', 'success')->where('exit_code', 0)
            ->when($current, fn ($query) => $query->whereKeyNot($current))
            ->orderByDesc('id')->limit(200)->get(['id', 'context', 'source_file_path'])
            ->first(fn (SupplierSyncRun $run): bool => (($run->context ?? [])['apply'] ?? null) === true && empty(($run->context ?? [])['skip_reason']));
        if (! $run) {
            return null;
        }
        if (! empty($run->context['price_date'])) {
            return CarbonImmutable::parse($run->context['price_date']);
        }
        $archived = $run->source_file_path ? Storage::disk('local')->path($run->source_file_path) : null;

        return $archived && is_file($archived) ? ChistyBeregPriceList::priceDate($archived) : null;
    }

    /**
     * SHA-256 of the data the offers provably hold: the latest run that could have written is a fully
     * successful application (context.apply, status success, exit code 0, archived source). Runs that
     * provably wrote nothing — skipped checks and dry runs (context.apply = false) — are passed over. Any
     * other later run (failed, partial, interrupted «running», or an older row without the apply mark) may
     * have written part of another file, so there is no hash to skip by and the file is applied again.
     */
    public static function lastAppliedSha256(): ?string
    {
        $current = app(SupplierSyncJournalRecorder::class)->activeRunId(self::COMMAND);
        $runs = SupplierSyncRun::query()->where('command', self::COMMAND)->where('status', '!=', 'skipped')
            ->when($current, fn ($query) => $query->whereKeyNot($current))
            ->orderByDesc('id')->limit(200)->get(['id', 'status', 'exit_code', 'context', 'source_file_sha256']);
        foreach ($runs as $run) {
            $apply = ($run->context ?? [])['apply'] ?? null;
            if ($apply === false) {
                continue; // a dry run writes nothing
            }

            return $apply === true && $run->status === 'success' && (int) $run->exit_code === 0 ? $run->source_file_sha256 : null;
        }

        return null;
    }

    /**
     * The file is complete enough to apply automatically, compared with the confirmed previous full snapshot:
     * the source the last proven application archived, or — when that cannot be read — the supplier's offers
     * in stock now (exactly what the import would zero). Daily files lose 2–5 % of articles over up to a week
     * (real files 29.10–09.12); a truncated export loses far more. Null when it may be applied.
     *
     * @param  list<array<string,mixed>>  $rows
     */
    private function incompleteReason(array $rows): ?string
    {
        $codes = array_flip(array_map('strval', array_column($rows, 'code')));
        [$baseline, $source] = self::confirmedSnapshot();
        $total = count($baseline);
        if ($total === 0) {
            return null; // nothing in stock that could be zeroed
        }
        $vanished = count(array_diff_key($baseline, $codes));
        if (count($codes) < (int) ceil($total * self::MIN_ROWS_RATIO)) {
            return sprintf('Файл неполный: %d артикулов, в подтверждённом снимке (%s) — %d. Автоматически не применяется, остатки и цены не изменены', count($codes), $source, $total);
        }
        if ($vanished > (int) floor($total * self::MAX_VANISHED_SHARE)) {
            return sprintf('Файл неполный: пропали %d из %d артикулов подтверждённого снимка (%s), допустимо до %d %%. Автоматически не применяется, остатки и цены не изменены', $vanished, $total, $source, (int) round(self::MAX_VANISHED_SHARE * 100));
        }

        return null;
    }

    /**
     * Articles of the confirmed previous full snapshot, keyed by code, and where they come from.
     *
     * @return array{0: array<string,int>, 1: string}
     */
    public static function confirmedSnapshot(): array
    {
        $current = app(SupplierSyncJournalRecorder::class)->activeRunId(self::COMMAND);
        $run = SupplierSyncRun::query()->where('command', self::COMMAND)->where('status', 'success')->where('exit_code', 0)
            ->when($current, fn ($query) => $query->whereKeyNot($current))
            ->orderByDesc('id')->limit(200)->get(['id', 'context', 'source_file_path'])
            ->first(fn (SupplierSyncRun $run): bool => (($run->context ?? [])['apply'] ?? null) === true && empty(($run->context ?? [])['skip_reason']));
        $archived = $run?->source_file_path ? Storage::disk('local')->path($run->source_file_path) : null;
        if ($archived && is_file($archived) && ($rows = ChistyBeregPriceList::parse($archived)) !== []) {
            return [array_flip(array_map('strval', array_column($rows, 'code'))), 'прогон #'.$run->id];
        }
        $supplier = Supplier::query()->where('code', self::SUPPLIER_CODE)->value('id');
        $inStock = $supplier ? SupplierProduct::query()->where('supplier_id', $supplier)->where('in_stock', true)->pluck('supplier_article')->map(fn ($code) => (string) $code)->all() : [];

        return [array_flip($inStock), 'остатки в наличии'];
    }

    private function noFile(): int
    {
        if ($this->option('if-new')) {
            app(SupplierSyncJournalRecorder::class)->skip(self::COMMAND, 'Прайс ещё не загружен');
            $this->line('metric.chisty_bereg.new_file=0');

            return self::SUCCESS;
        }
        $this->line('metric.chisty_bereg.rows=0');
        $this->error('Нет загруженного файла Чистого берега или в нём нет строк.');

        return self::FAILURE;
    }

    private function importFile(string $path, string $sha = ''): int
    {
        $rows = ChistyBeregPriceList::parse($path);
        if ($rows === []) {
            $this->line('metric.chisty_bereg.rows=0');
            $this->error('Нет загруженного файла Чистого берега или в нём нет строк.');

            return self::FAILURE;
        }

        // An empty required number would be written as 0: the mail import rejects such a file before any write.
        if ($this->option('apply') && $this->option('strict-numbers') && ($blank = array_values(array_filter($rows, fn ($row) => ($row['blank'] ?? []) !== []))) !== []) {
            $first = $blank[0];
            $reason = sprintf('Пустые обязательные числовые ячейки в %d строках (первая: %s — %s). Пустая ячейка не равна нулю: файл не применён, остатки и цены не изменены',
                count($blank), $first['code'], implode(', ', $first['blank']));
            $journal = app(SupplierSyncJournalRecorder::class);
            $journal->annotate(self::COMMAND, ['rejected' => 'blank_numbers']);
            $journal->skip(self::COMMAND, $reason);
            $this->line('metric.chisty_bereg.blank_numbers='.count($blank));
            $this->line('Пропуск: '.$reason);

            return self::SUCCESS;
        }
        // Rows missing from the file are zeroed below: an automatic run first checks the file is complete.
        if ($this->option('apply') && $this->option('if-new') && ($reason = $this->incompleteReason($rows)) !== null) {
            $journal = app(SupplierSyncJournalRecorder::class);
            $journal->annotate(self::COMMAND, ['incomplete' => true]);
            $journal->skip(self::COMMAND, $reason);
            $this->line('metric.chisty_bereg.incomplete=1');
            $this->line('Пропуск: '.$reason);

            return self::SUCCESS;
        }
        if ($this->option('apply')) {
            app(SupplierSyncJournalRecorder::class)->annotate(self::COMMAND, ['articles' => count(array_unique(array_column($rows, 'code')))]);
        }

        $supplier = $this->option('apply') ? $this->supplier() : Supplier::query()->where('code', self::SUPPLIER_CODE)->first();
        [$rows, $stats] = $this->classify($rows, $supplier);
        if (! $this->option('apply')) {
            // Where the rows go: linked or not, per supplier category and per brand.
            foreach (['category' => 'category', 'brand' => 'brand'] as $label => $field) {
                foreach (collect($rows)->groupBy(fn ($row) => Str::slug((string) $row[$field]) ?: 'none') as $group => $items) {
                    $this->line(sprintf('audit.chisty_bereg.%s=%s:%d:%d', $label, Str::limit($group, 60, ''), $items->count(), $items->whereNotNull('product_id')->count()));
                }
            }
            foreach ($rows as $row) {
                if ($row['product_id'] && self::isDiscounted($row['name'])) {
                    $this->line(sprintf('audit.chisty_bereg.discounted=%s:%d', $row['code'], $row['product_id']));
                }
            }
            foreach ($stats as $key => $value) {
                $this->line("metric.chisty_bereg.{$key}={$value}");
            }

            return self::SUCCESS;
        }

        $stats += $this->apply($rows, $supplier);
        foreach ($stats as $key => $value) {
            $this->line("metric.chisty_bereg.{$key}={$value}");
        }

        // Partial is not a successful application: the journal must not credit this file, so --if-new retries it.
        return $stats['errors'] ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{0:list<array<string,mixed>>,1:array<string,int>} */
    private function classify(array $rows, ?Supplier $supplier): array
    {
        $links = $supplier
            ? SupplierProduct::query()->where('supplier_id', $supplier->id)->whereNotNull('product_id')->pluck('product_id', 'supplier_article')
            : collect();
        $brands = DB::table('brands')->pluck('name', 'id')->map(fn ($name) => self::brandKey((string) $name));
        $productBrand = [];
        $bySku = $byName = $byModel = [];
        foreach (DB::table('products')->where('is_archived', false)->get(['id', 'sku', 'name', 'brand_id']) as $product) {
            $productBrand[(int) $product->id] = (string) ($brands[$product->brand_id] ?? '');
            if ($productBrand[(int) $product->id] !== '' && ($model = self::modelKey((string) $product->name, $productBrand[(int) $product->id])) !== '') {
                $byModel[$productBrand[(int) $product->id]][$model][] = (int) $product->id;
            }
            if (($sku = self::key((string) $product->sku)) !== '') {
                $bySku[$sku][] = (int) $product->id;
            }
            $byName[self::nameKey((string) $product->name)][] = (int) $product->id;
        }
        $byArticle = [];
        foreach (DB::table('supplier_products')->whereNotNull('product_id')->when($supplier, fn ($q) => $q->where('supplier_id', '!=', $supplier->id))
            ->get(['supplier_article', 'product_id']) as $link) {
            if (($article = self::key((string) $link->supplier_article)) !== '') {
                $byArticle[$article][] = (int) $link->product_id;
            }
        }
        // Linked to another card of the same brand only: a manufacturer code repeats across brands.
        $sure = function (array $ids, string $brand) use ($productBrand): ?int {
            $ids = array_values(array_unique($ids));
            if (count($ids) !== 1) {
                return null;
            }
            $cardBrand = $productBrand[$ids[0]] ?? '';

            return $brand === '' || $cardBrand === '' || $cardBrand === $brand ? $ids[0] : null;
        };

        $stats = ['rows' => count($rows), 'linked_before' => 0, 'maker_code' => 0, 'exact_name' => 0, 'suggested' => 0, 'unlinked' => 0, 'in_stock' => 0, 'discounted' => 0, 'discounted_linked' => 0];
        $claimed = $links->flip();
        foreach ($rows as &$row) {
            $brand = in_array(mb_strtolower($row['brand']), ['', 'без бренда'], true) ? '' : self::brandKey($row['brand']);
            $productId = (int) ($links[$row['code']] ?? 0);
            $reason = $productId ? 'linked_before' : null;
            // «УЦЕНКА» is one worn piece with the maker's code of the new product: its price must not reach the card.
            // Only a link made earlier stays (a person may sell the piece on purpose); it is counted for a check.
            if (self::isDiscounted($row['name'])) {
                $stats['discounted']++;
                $stats['discounted_linked'] += (int) ($productId > 0);
                $row['product_id'] = $productId ?: null;
                $row['match_reason'] = $reason;
                $row['suggested_product_id'] = null;
                $stats[$reason ?? 'unlinked']++;
                $stats['in_stock'] += (int) ($row['free'] > 0);

                continue;
            }
            $makerKey = self::key($row['maker_code']);
            if (! $productId && strlen($makerKey) >= 5 && preg_match('/\d/', $makerKey) === 1
                && ($id = $sure($bySku[$makerKey] ?? [], $brand) ?? $sure($byArticle[$makerKey] ?? [], $brand))) {
                [$productId, $reason] = [$id, 'maker_code'];
            }
            if (! $productId && ($id = $sure($byName[self::nameKey($row['name'])] ?? [], $brand))) {
                [$productId, $reason] = [$id, 'exact_name'];
            }
            $row['product_id'] = $productId ?: null;
            $row['match_reason'] = $reason;
            // Not sure enough to link: the one card of the brand with the same model is offered for confirmation.
            $row['suggested_product_id'] = null;
            if (! $productId && $brand !== '' && ($model = self::modelKey($row['name'], $brand)) !== '') {
                $candidates = array_values(array_unique(array_filter($byModel[$brand][$model] ?? [], fn (int $id) => ! isset($claimed[$id]))));
                if (count($candidates) === 1) {
                    $row['suggested_product_id'] = $candidates[0];
                    $reason = 'suggested';
                }
            }
            $stats[$reason ?? 'unlinked']++;
            $stats['in_stock'] += (int) ($row['free'] > 0);
        }
        unset($row);

        return [$rows, $stats];
    }

    /** @return array<string,int> */
    private function apply(array $rows, Supplier $supplier): array
    {
        $sync = SupplierSync::query()->updateOrCreate(['key' => 'chisty_bereg_price'], [
            'supplier_id' => $supplier->id,
            'name' => self::SUPPLIER_NAME,
            'code' => self::SUPPLIER_CODE,
            'title' => 'Чистый берег: остатки и цены',
            'description' => 'Ежедневный файл «Остатки и цены Чистого берега»: опт, РРЦ и свободный остаток. Загрузка на странице поставщика.',
            'command' => 'supplier:sync-chisty-bereg',
            'source_url' => 'https://www.bereg.by/',
            'is_active' => true,
            'last_run_at' => now(),
            'last_status' => 'running',
        ]);
        $stats = ['offers' => 0, 'retail_updated' => 0, 'retail_proposed' => 0, 'retail_from_other_supplier' => 0, 'retail_market' => 0, 'retail_no_candidate' => 0, 'retail_kept_onec_or_sale' => 0, 'gone_from_file' => 0, 'errors' => 0];
        $retailRule = app(SupplierRetailPrice::class);
        $touched = [];
        $seen = [];
        foreach ($rows as $row) {
            $seen[] = $row['code'];
            try {
                $linkId = SupplierProduct::query()->firstOrCreate(['supplier_id' => $supplier->id, 'supplier_article' => $row['code']])->id;
                [$link, $product, $market] = DB::transaction(function () use ($linkId, $row, $sync): array {
                    $link = SupplierProduct::query()->whereKey($linkId)->lockForUpdate()->firstOrFail();
                    // Classification may predate another job's completed binding.
                    $productId = $link->product_id ?: $row['product_id'];
                    $product = $productId ? Product::query()->find($productId) : null;
                    if ($product?->merged_into_product_id) {
                        $product = Product::findOrFail($product->merged_into_product_id);
                    }
                    $market = (array) $link->raw;
                    $link->fill([
                        'supplier_sync_id' => $sync->id,
                        'product_id' => $product?->id,
                        'product_sku' => $product?->sku,
                        'supplier_article_normalized' => $row['code'],
                        'supplier_article_compact' => $row['code'],
                        'supplier_name' => $row['name'],
                        'source_url' => 'https://www.bereg.by/search/?q='.$row['code'],
                        'price' => $row['wholesale'] ?: null,
                        'price_byn' => $row['wholesale'] ?: null,
                        'currency' => 'BYN',
                        'currency_rate' => 1,
                        'in_stock' => $row['free'] > 0,
                        'stock_quantity' => $row['free'],
                        'stock_status' => $row['free'] > 0 ? 'in_stock' : 'out_of_stock',
                        'stock_text' => $row['free'] > 0 ? 'На складе Чистого берега: '.rtrim(rtrim(number_format($row['free'], 2, '.', ''), '0'), '.').' '.$row['unit'] : 'Нет на складе',
                        'warehouse_name' => 'Чистый берег',
                        'last_stock_synced_at' => now(),
                        // A manual link made in the admin keeps its mark.
                        'match_status' => $product ? 'matched' : ($row['suggested_product_id'] ? 'suggested' : 'unmatched'),
                        'match_confidence' => $product ? ($link->match_confidence ?: $row['match_reason']) : null,
                        'raw' => ['suggested_product_id' => $product ? null : $row['suggested_product_id'], 'maker_code' => $row['maker_code'], 'brand' => $row['brand'], 'category' => $row['category'], 'unit' => $row['unit'],
                            'pack' => $row['pack'], 'stock' => $row['stock'], 'reserve' => $row['reserve'], 'retail' => $row['rrc'] ?: null,
                            'market_price' => $market['market_price'] ?? null, 'market_checked_at' => $market['market_checked_at'] ?? null,
                            // Marks of the background jobs: a new file must not send the cards back to their queues.
                            'photo_searched_at' => $market['photo_searched_at'] ?? null, 'specs_refilled_at' => $market['specs_refilled_at'] ?? null,
                            'model' => trim(($row['maker_code'] !== '' ? 'Код произв. '.$row['maker_code'] : '').' · '.$row['brand'].' · '.$row['category'], ' ·')],
                        'last_synced_at' => now(),
                    ])->save();

                    return [$link, $product, $market];
                }, 3);
                $stats['offers']++;
                if (! $product) {
                    continue;
                }
                // One retail per card: the minimum РРЦ (or market price) of its suppliers; a held card gets a proposal.
                $retail = $retailRule->apply($product, self::COMMAND);
                match ($retail['action']) {
                    'updated' => $stats['retail_updated']++,
                    'proposed' => $stats['retail_proposed']++,
                    'no_candidate' => $stats['retail_no_candidate']++,
                    'onec', 'sale' => $stats['retail_kept_onec_or_sale']++,
                    default => null,
                };
                if ($retail['candidate'] && in_array($retail['action'], ['updated', 'proposed'], true)) {
                    $stats['retail_from_other_supplier'] += (int) ($retail['candidate']['supplier_id'] !== (int) $supplier->id);
                    $stats['retail_market'] += (int) ($retail['candidate']['basis'] === 'market');
                }
                if ($product->brand_id) {
                    $supplier->brands()->syncWithoutDetaching([$product->brand_id]);
                }
                $touched[] = (int) $product->id;
            } catch (\Throwable $e) {
                $stats['errors']++;
                $this->warn($row['code'].': '.$e->getMessage());
            }
        }
        // Rows missing from today's file are not on the supplier's stock any more.
        foreach (SupplierProduct::query()->where('supplier_id', $supplier->id)->whereNotIn('supplier_article', $seen)->where('in_stock', true)->get() as $gone) {
            $gone->forceFill(['in_stock' => false, 'stock_quantity' => 0, 'stock_status' => 'out_of_stock', 'stock_text' => 'Нет в файле поставщика', 'last_stock_synced_at' => now()])->save();
            $stats['gone_from_file']++;
            if ($gone->product_id) {
                $touched[] = (int) $gone->product_id;
            }
        }

        app(SupplierProductAvailabilityService::class)->refreshMany(array_values(array_unique($touched)));
        $sync->forceFill(['last_status' => $stats['errors'] ? 'partial' : 'updated', 'last_exit_code' => $stats['errors'] ? 1 : 0, 'last_run_at' => now()])->save();

        return $stats;
    }

    public static function isDiscounted(string $name): bool
    {
        return Str::startsWith(mb_strtolower(trim($name)), 'уценка');
    }

    /** The РРЦ, or the market price above опт where the file leaves no margin. */
    public static function retailPrice(float $wholesale, float $rrc, mixed $market): float
    {
        if ($rrc > $wholesale + 0.005 || ! is_numeric($market) || (float) $market <= $wholesale + 0.005) {
            return $rrc;
        }

        return round((float) $market, 2);
    }

    private function supplier(): Supplier
    {
        return Supplier::query()->firstOrCreate(['code' => self::SUPPLIER_CODE], [
            'name' => self::SUPPLIER_NAME,
            'currency' => 'BYN',
            'currency_rate' => 1,
            'is_active' => true,
            'notes' => 'Инженерная сантехника и отопление, bereg.by. Остатки и цены — ежедневный xls, загрузка на этой странице.',
        ]);
    }

    /** Words around the model in a title («Насос циркуляционный …», «Радиатор стальной панельный …»). */
    private const DESCRIPTIVE = ['насос', 'насосы', 'циркуляционный', 'поверхностный', 'скважинный', 'дренажный', 'погружной', 'насосная', 'станция',
        'котел', 'котёл', 'газовый', 'настенный', 'напольный', 'двухконтурный', 'одноконтурный', 'электрический', 'электрокотел', 'твердотопливный',
        'конденсационный', 'радиатор', 'радиаторы', 'стальной', 'панельный', 'биметаллический', 'алюминиевый', 'секционный', 'водонагреватель',
        'бойлер', 'косвенного', 'нагрева', 'накопительный', 'электрический', 'бак', 'расширительный', 'мембранный', 'для', 'отопления', 'водоснабжения',
        'с', 'и', 'в', 'на', 'гвс', 'л', 'литров', 'вт', 'квт', 'мм',
        // The supplier ends every title with the country of make.
        'россия', 'рф', 'китай', 'италия', 'германия', 'беларусь', 'рб', 'польша', 'турция', 'словения', 'чехия', 'сербия', 'франция', 'испания',
        'дания', 'швеция', 'финляндия', 'корея', 'япония', 'украина', 'венгрия', 'австрия', 'швейцария', 'нидерланды', 'бельгия', 'португалия', 'литва',
        'латвия', 'эстония', 'болгария', 'румыния', 'словакия', 'великобритания', 'сша', 'индия', 'тайвань', 'вьетнам', 'малайзия', 'израиль', 'казахстан'];

    /** Model tokens without the brand, the descriptive words and the country; empty when the title names no number. */
    public static function modelKey(string $name, string $brand): string
    {
        $text = mb_strtolower(str_replace(['ё', 'Ё'], 'е', $name));
        $text = preg_replace('/(?<=\d)(?=\p{L})|(?<=\p{L})(?=\d)/u', ' ', $text) ?? $text;
        $brandTokens = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(str_replace('-', ' ', $brand))) ?: [];
        $tokens = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $text) ?: [] as $token) {
            if ($token === '' || in_array($token, self::DESCRIPTIVE, true) || in_array($token, $brandTokens, true) || Str::slug($token, '') === $brand) {
                continue;
            }
            $tokens[] = ltrim($token, '0') === '' ? '0' : (preg_match('/^\d+$/', $token) ? ltrim($token, '0') : $token);
        }

        // The words in any order: «Котел электрический MK-S 21 ZOTA» and «Электрокотел ZOTA MK-S 21» are one model.
        $tokens = array_values(array_unique($tokens));
        sort($tokens);

        return count($tokens) >= 2 && preg_grep('/\d/', $tokens) ? implode(' ', $tokens) : '';
    }

    private static function key(string $value): string
    {
        return preg_replace('/[^A-ZА-ЯЁ0-9]+/u', '', mb_strtoupper($value)) ?? '';
    }

    private static function nameKey(string $value): string
    {
        return trim(preg_replace('/[^a-zа-я0-9]+/u', ' ', mb_strtolower(str_replace('ё', 'е', $value))) ?? '');
    }

    /** «РЕХАУ» and «REHAU», «PRO AQUA» and «Pro Aqua» are one brand. */
    private static function brandKey(string $brand): string
    {
        $key = Str::slug($brand, '');

        return match ($key) {
            'rekhau', 'rehau' => 'rehau',
            default => $key,
        };
    }
}
