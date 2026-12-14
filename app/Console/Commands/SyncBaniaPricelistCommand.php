<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\SupplierProduct;
use App\Models\SupplierReviewDecision;
use App\Services\Integrations\BaniaOfferFreshness;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

class SyncBaniaPricelistCommand extends Command
{
    protected $signature = 'supplier:sync-bania-pricelist
        {--dry-run : Preview changes without writing to the database}
        {--apply : Update BANIA supplier_products from the price list}
        {--price-file= : Path to a local XLSX/CSV file}
        {--sheet-url= : Google Sheets URL to download}
        {--folder-url= : Google Drive folder with the named BANIA stock and retail workbooks}
        {--retail-price-file= : Path to a local BANIA retail XLSX/CSV file}
        {--retail-sheet-url= : Google Sheets URL with BANIA retail prices}
        {--sync-retail-prices : Update products.price from the retail price list when a confident row is found}
        {--repair-supplier-articles : Replace stale/generic BANIA articles only for a unique exact product-title match}
        {--create-missing-products : Disabled for BANIA; unmatched price rows are reported without creating catalog products}
        {--limit= : Process only the first N price rows}
        {--mark-missing-out-of-stock : Mark linked BANIA rows missing from the price list as out_of_stock}
        {--archive-missing-products : Archive products whose BANIA wholesale rows disappeared and which have no other supplier links}
        {--audit-links : Read-only: list BANIA rows whose supplier title names another model than the card they feed}
        {--unlink-mismatched=* : Card ids: take BANIA rows of another model off them (with --apply), revoking their approvals}
        {--relink-own-model=* : Card ids: link the free BANIA row of the very model of each card (with --apply)}
        {--attach-retail-only=* : CARD_ID:BANIA_ARTICLE — a retail-only BANIA row for a card the price lists miss (with --apply)}
        {--suggest-retail=* : Card ids: list the BANIA retail row of the own model of each card}
        {--stock-only : Only the stock workbook: supplier cost and presence, no retail file and no products.price changes (the 15-minute run)}
        {--if-changed : With --apply: skip when the stock rows equal the last applied ones and that application is recent}';

    protected $description = 'Sync BANIA supplier cost/stock and optionally catalogue RRP from the named Drive workbooks.';

    private const SUPPLIER_CODE = 'bania';

    private const DEFAULT_FOLDER_URL = 'https://drive.google.com/drive/folders/108zmF6VlM-AWiRgXaMK9BFFqgz2iAdNG';

    private const STOCK_WORKBOOK_NAME = 'Наличие товара (без фото).xlsx';

    private const RETAIL_WORKBOOK_NAME = 'Рекомендуемые розничные цены.xlsx';

    private const DEFAULT_SHEET_URL = 'https://docs.google.com/spreadsheets/d/1R2qoKV_NKlOAwaBb5dC58CjRawHXJGGX/edit?gid=1105454588#gid=1105454588';

    private const DEFAULT_RETAIL_SHEET_URL = 'https://docs.google.com/spreadsheets/d/1tdKCGzoMoeYQngx2ggeI9DifxHKSDMPc/edit?gid=1529722532#gid=1529722532';

    private const CACHE_PATH = 'supplier-cache/bania-pricelist.xlsx';

    private const RETAIL_CACHE_PATH = 'supplier-cache/bania-retail-pricelist.xlsx';

    /** Only one run writes BANIA offers at a time: the 15-minute stock run and the daily full run share it. */
    private const APPLY_LOCK = 'supplier:sync-bania-pricelist:apply';

    /** Fingerprint of the last applied stock rows: {hash, at}. */
    private const APPLIED_STOCK_KEY = 'supplier:sync-bania-pricelist:applied-stock';

    /** An unchanged row is re-confirmed at least this often, well inside the 24 h presence and 48 h hold windows. */
    private const RECONFIRM_AFTER_HOURS = 6;

    private const PRODUCTION_BRANDS = [
        'Везувий',
        'Теплодар',
        'TMF',
        'Термофор',
        'Everest',
        'Эверест',
        'Этна',
        'ЭТНА',
        'DoorWood',
        'ASTON',
        'НМК',
        'KARINA',
        'Сибирь',
        'Север',
        'Prometall',
        'Рубцовский литейный комплекс ЛДВ',
        'Банька',
    ];

    private const ALLOWED_CATEGORY_SLUGS = [
        'pechki',
        'pechi',
        'pechi-kaminy',
        'kaminy',
        'topki',
        'kotly',
        'kotly-na-drovah',
        'belorusskie-kotly',
        'kombinirovannye-kotly',
        'kotly-na-ugle',
        'kotly-na-pelletah',
        'pechnoe-i-kaminnoe-lite',
        'dveri-dlya-ban-i-saun',
        'aksessuary-dlya-bani',
        'kaminnye-nabory',
        'mangaly',
    ];

    private const ALLOWED_CATEGORY_NAMES = [
        'Отделка для парной',
        'Камни для печей',
        'Камни для бани',
        'Аксессуары для бани',
        'Обливные устройства для бани',
        'Вентиляционные клапаны и решётки для бани',
        'Дровницы и каминные принадлежности',
        'Каминные наборы',
        'Мангалы',
        'Казаны',
        'Печи для казана',
        'Комплектующие для мангала',
        'Керамические грили',
        'Мобильная баня',
    ];

    private array $reportRows = [];

    private array $manualRows = [];

    private array $appliedManualLinkIndex = [];

    private array $driveFolderWorkbookUrls = [];

    private int $duplicatePriceArticlesSkipped = 0;

    private int $duplicateRetailArticlesSkipped = 0;

    /** @var array<string, true> */
    private array $duplicatePriceArticles = [];

    private array $normalizedNames = [];

    private array $modelIdentities = [];

    /** Known catalogue titles whose supplier wording omits a material token. */
    private const ARTICLE_OVERRIDES_BY_SKU = [
        'PS-003.824' => '34000',
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run') || ! $apply;
        $syncRetailPrices = (bool) $this->option('sync-retail-prices');
        $repairSupplierArticles = (bool) $this->option('repair-supplier-articles');
        $createMissingProducts = (bool) $this->option('create-missing-products');
        $limit = $this->option('limit') !== null ? max(0, (int) $this->option('limit')) : null;

        $this->line($dryRun
            ? '<fg=yellow;options=bold>DRY RUN: database will not be changed.</>'
            : '<fg=red;options=bold>APPLY: supplier_products stock/cost will be updated.</>');

        $supplier = DB::table('suppliers')->where('code', self::SUPPLIER_CODE)->first(['id', 'name']);
        if (! $supplier) {
            $this->error('BANIA supplier is not registered.');

            return self::FAILURE;
        }
        if ($this->option('audit-links')) {
            return $this->auditLinks((int) $supplier->id);
        }
        if ($this->option('attach-retail-only')) {
            foreach ((array) $this->option('attach-retail-only') as $pair) {
                [$productId, $article] = array_pad(explode(':', (string) $pair, 2), 2, '');
                $product = DB::table('products')->where('id', (int) $productId)->first(['id', 'name', 'sku']);
                $normalized = $this->normalizeArticle($article);
                $this->line(sprintf('audit.bania_links.relink=%d:0:%d', (int) $productId, $product && $normalized !== '' ? 9 : 0));
                if ($product && $normalized !== '' && ! $dryRun) {
                    $this->createRetailOnlyRow((int) $supplier->id, $product, ['article' => $article, 'norm_article' => $normalized, 'name' => $product->name]);
                }
            }

            return self::SUCCESS;
        }
        if ($this->option('unlink-mismatched')) {
            return $this->unlinkMismatched((int) $supplier->id, array_map('intval', (array) $this->option('unlink-mismatched')), ! $dryRun);
        }

        $stockOnly = (bool) $this->option('stock-only');
        if ($stockOnly) {
            // Retail prices come only from the daily run with the retail workbook.
            $syncRetailPrices = false;
        }

        $lock = $dryRun ? null : Cache::lock(self::APPLY_LOCK, 2 * 3600);
        // The frequent stock run yields to a run in progress; the daily full run waits for it, so its retail step is never lost.
        if ($lock && ! ($stockOnly ? $lock->get() : $this->blockForLock($lock))) {
            $this->warn('Another BANIA price-list run is applying; skipped.');
            $this->line('metric.bania_sync.skipped_locked=1');

            return $stockOnly ? self::SUCCESS : self::FAILURE;
        }

        try {
            return $this->syncFromPriceLists($supplier, $dryRun, $stockOnly, $syncRetailPrices, $repairSupplierArticles, $createMissingProducts, $limit);
        } finally {
            $lock?->release();
        }
    }

    private function blockForLock($lock): bool
    {
        try {
            return (bool) $lock->block(15 * 60);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return false;
        }
    }

    private function syncFromPriceLists(object $supplier, bool $dryRun, bool $stockOnly, bool $syncRetailPrices, bool $repairSupplierArticles, bool $createMissingProducts, ?int $limit): int
    {
        if (! $dryRun && ! $limit && ! $this->option('relink-own-model') && ! $this->option('suggest-retail')) {
            $held = app(BaniaOfferFreshness::class)->quarantine((int) $supplier->id);
            $this->line('BANIA stale offers requiring confirmation: '.$held);
        }

        try {
            $priceFile = $this->resolvePriceFile();
        } catch (\Throwable $e) {
            $this->error('Price file download failed: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! $priceFile || ! file_exists($priceFile)) {
            $this->error('Price file not found.');

            return self::FAILURE;
        }

        try {
            $rows = $this->readPriceRows($priceFile);
            if ($rows === []) {
                throw new \RuntimeException('Wholesale price list contains no usable rows.');
            }
        } catch (\Throwable $e) {
            $this->error('Failed to read price list: '.$e->getMessage());

            return self::FAILURE;
        }

        $stockFingerprint = $this->stockFingerprint($rows);
        if ($this->option('if-changed') && ! $dryRun && ($reason = $this->unchangedStockReason($stockFingerprint)) !== null) {
            $this->line('metric.bania_sync.unchanged_file=1');
            $this->info('Skipped: '.$reason);

            return self::SUCCESS;
        }

        $retailIndexes = ['article' => [], 'rows' => []];
        try {
            $retailFile = $stockOnly ? null : $this->resolveRetailPriceFile();
            if ($retailFile && file_exists($retailFile)) {
                $retailRows = $this->readRetailRows($retailFile);
                $retailIndexes = $this->buildRetailIndexes($retailRows);
                $this->info('BANIA retail price rows loaded: '.count($retailRows));
                if ($syncRetailPrices && $retailRows === []) {
                    throw new \RuntimeException('Retail price list contains no usable rows.');
                }
            } elseif ($syncRetailPrices) {
                throw new \RuntimeException('Retail price file is missing.');
            } elseif ($stockOnly) {
                $this->line('Stock-only run: the retail workbook is not read and products.price is not changed.');
            }
        } catch (\Throwable $e) {
            $this->warn('Retail price list was not loaded: '.$e->getMessage());
            if ($syncRetailPrices) {
                return self::FAILURE;
            }
        }

        if ($this->option('relink-own-model')) {
            return $this->relinkOwnModel((int) $supplier->id, array_map('intval', (array) $this->option('relink-own-model')), ! $dryRun, $retailIndexes);
        }
        if ($this->option('suggest-retail')) {
            return $this->suggestRetail(array_map('intval', (array) $this->option('suggest-retail')), $retailIndexes);
        }

        if ($limit !== null && $limit > 0) {
            $rows = array_slice($rows, 0, $limit);
        }

        $supplierProducts = $this->loadBaniaSupplierProducts((int) $supplier->id);
        $supplierProductsTotal = count($supplierProducts);
        $supplierProducts = array_values(array_filter(
            $supplierProducts,
            fn (object $supplierProduct): bool => $this->isAllowedSupplierProduct($supplierProduct)
        ));
        $this->appliedManualLinkIndex = $this->loadAppliedManualLinkIndex();
        $indexes = $this->buildIndexes($supplierProducts);
        $now = now();
        $matchedSupplierProductIds = [];
        $changedProductIds = [];
        $stats = [
            'price_rows' => count($rows),
            'matched' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'manual_review' => 0,
            'cost_above_retail' => 0,
            'cost_above_retail_stock_closed' => 0,
            'recently_confirmed_skipped' => 0,
            'skipped_unrelated' => 0,
            'skipped_empty_price' => 0,
            'errors' => 0,
            'missing_marked_out_of_stock' => 0,
            'retail_price_synced' => 0,
            'retail_only_synced' => 0,
            'retail_price_suggested' => 0,
            'retail_price_missing' => 0,
            'retail_price_skipped_manual_review' => 0,
            'retail_price_skipped_suspicious_jump' => 0,
            'retail_price_skipped_other_model' => 0,
            'supplier_article_repaired' => 0,
            'supplier_article_repair_skipped_conflict' => 0,
            'manual_review_resolved' => 0,
            'missing_archived' => 0,
            'missing_kept_other_suppliers' => 0,
            'restored_from_archive' => 0,
            'created_from_price_list' => 0,
            'create_missing_candidate' => 0,
            'create_missing_skipped_out_of_stock' => 0,
            'create_missing_skipped_empty_price' => 0,
            'create_missing_skipped_no_retail' => 0,
            'create_missing_skipped_duplicate_article' => 0,
            'create_missing_skipped_auto_disabled' => 0,
            'duplicate_price_articles_skipped' => $this->duplicatePriceArticlesSkipped,
            'duplicate_retail_articles_skipped' => $this->duplicateRetailArticlesSkipped,
        ];

        foreach ($rows as $row) {
            try {
                $match = $this->matchRow($row, $indexes, $supplierProducts);
                if (($match['action'] ?? '') === 'manual_review') {
                    if ($this->wasManualLinkApproved($row, $match)) {
                        $stats['manual_review_resolved']++;

                        continue;
                    }

                    $stats['manual_review']++;
                    $match['retail_match'] = $this->matchRetailForPriceRow($row, $retailIndexes, $match['supplier_product'] ?? null);

                    if (($match['retail_match']['price'] ?? null) !== null) {
                        $stats['retail_price_suggested']++;
                    } else {
                        $stats['retail_price_skipped_manual_review']++;
                    }

                    $this->addManualRow($row, $match);
                    $this->addReportRow($row, $match, 'manual_review');

                    continue;
                }

                if (($match['action'] ?? '') === 'skipped_unrelated') {
                    if ($createMissingProducts) {
                        $createResult = $this->createMissingProductFromPriceRow($row, $retailIndexes, (int) $supplier->id, $dryRun, $now);
                        $stats[$createResult['stat']]++;

                        if (! empty($createResult['product_id'])) {
                            $changedProductIds[(int) $createResult['product_id']] = true;
                        }

                        if (! empty($createResult['supplier_product_id'])) {
                            $matchedSupplierProductIds[(int) $createResult['supplier_product_id']] = true;
                        }

                        continue;
                    }

                    $stats['skipped_unrelated']++;

                    continue;
                }

                $supplierProduct = $match['supplier_product'] ?? null;
                if (! $supplierProduct) {
                    $stats['manual_review']++;
                    $this->addManualRow($row, $match + ['reason' => 'no confident supplier_product match']);
                    $this->addReportRow($row, $match, 'manual_review');

                    continue;
                }

                if (isset($matchedSupplierProductIds[(int) $supplierProduct->id])) {
                    if ($this->wasManualLinkApproved($row, $match)) {
                        $stats['manual_review_resolved']++;

                        continue;
                    }

                    $stats['manual_review']++;
                    $duplicateMatch = array_merge($match, ['reason' => 'price list contains another row for the same BANIA supplier_product']);
                    $duplicateMatch['retail_match'] = $this->matchRetailForPriceRow($row, $retailIndexes, $supplierProduct);
                    if (($duplicateMatch['retail_match']['price'] ?? null) !== null) {
                        $stats['retail_price_suggested']++;
                    } else {
                        $stats['retail_price_skipped_manual_review']++;
                    }
                    $this->addManualRow($row, $duplicateMatch);
                    $this->addReportRow($row, $duplicateMatch, 'manual_review');

                    continue;
                }

                $matchedSupplierProductIds[(int) $supplierProduct->id] = true;
                $stats['matched']++;
                $retailMatch = $this->matchRetailForPriceRow($row, $retailIndexes, $supplierProduct);
                $match['retail_match'] = $retailMatch;

                if ($row['price'] === null || $row['price'] <= 0) {
                    $stats['skipped_empty_price']++;
                    $this->addReportRow($row, $match, 'skipped_empty_price');

                    continue;
                }

                if ($this->supplierCostAboveRetail($supplierProduct, (float) $row['price'], $retailMatch['price'] ?? null)) {
                    $stats['cost_above_retail']++;
                    $reviewMatch = array_merge($match, [
                        'reason' => sprintf(
                            'supplier cost %.2f is above product retail %.2f; check price-list match or retail price',
                            (float) $row['price'],
                            (float) $supplierProduct->product_price
                        ),
                    ]);
                    $this->addManualRow($row, $reviewMatch);
                    $this->addReportRow($row, $reviewMatch, 'cost_above_retail');
                    // The price needs a person, but «под заказ»/«нет» is safe to show at once; «в наличии» is not.
                    if (! $this->isAvailableStock($row['stock_status'])
                        && ((bool) $supplierProduct->in_stock || (string) $supplierProduct->stock_status !== $row['stock_status'])) {
                        $stats['cost_above_retail_stock_closed']++;
                        if (! $dryRun) {
                            $this->closeSupplierStock($supplierProduct, $row, $now);
                            if ($supplierProduct->product_id) {
                                $this->refreshProductAvailability((int) $supplierProduct->product_id, $now);
                            }
                        }
                    }

                    continue;
                }

                $newInStock = $this->isAvailableStock($row['stock_status']);
                $repairArticle = false;
                if ($repairSupplierArticles && str_starts_with((string) ($match['match_type'] ?? ''), 'title')) {
                    $repairArticle = $this->canRepairSupplierArticle((int) $supplier->id, $supplierProduct, $row);
                    if (! $repairArticle && $this->supplierArticleDiffers($supplierProduct, $row)) {
                        $stats['supplier_article_repair_skipped_conflict']++;
                    }
                }
                $changed = $this->hasSupplierProductChanges($supplierProduct, $row, $newInStock, $repairArticle);
                $retailChanged = $this->hasRetailPriceChange($supplierProduct, $retailMatch);
                if ($retailChanged && ! $this->retailRowFitsCard($supplierProduct, $retailMatch)) {
                    $retailChanged = false;
                    $stats['retail_price_skipped_other_model']++;
                }
                $suspiciousRetailJump = $this->isSuspiciousRetailPriceJump($supplierProduct, $retailMatch);
                if ($suspiciousRetailJump) {
                    $retailChanged = false;
                    $stats['retail_price_skipped_suspicious_jump']++;
                }
                if (! $changed) {
                    if (! $syncRetailPrices || ! $retailChanged) {
                        if ($stockOnly && $this->recentlyConfirmed($supplierProduct, $now)) {
                            // Same cost and presence, checked a short while ago: no write every 15 minutes.
                            $stats['recently_confirmed_skipped']++;
                            $stats['unchanged']++;
                            $this->addReportRow($row, $match, 'unchanged');

                            continue;
                        }
                        if (! $dryRun) {
                            $this->updateSupplierProduct($supplierProduct, $row, $newInStock, $now, $repairArticle);
                            if ($syncRetailPrices && $retailMatch && ! $suspiciousRetailJump && $this->retailRowFitsCard($supplierProduct, $retailMatch)) {
                                $this->updateProductRetailPrice($supplierProduct, $retailMatch, $now);
                            }
                            if ($supplierProduct->product_id) {
                                $this->refreshProductAvailability((int) $supplierProduct->product_id, $now);
                            }
                        }
                        $stats['unchanged']++;
                        if (($retailMatch['price'] ?? null) !== null) {
                            $stats['retail_price_suggested']++;
                        } else {
                            $stats['retail_price_missing']++;
                        }
                        $this->addReportRow($row, $match, 'unchanged');

                        continue;
                    }
                }

                if (! $dryRun) {
                    // A successful unchanged observation is a fresh stock check too.
                    if ($changed || $syncRetailPrices) {
                        $this->updateSupplierProduct($supplierProduct, $row, $newInStock, $now, $repairArticle);
                        if ($repairArticle) {
                            $stats['supplier_article_repaired']++;
                        }
                    }
                    if ($syncRetailPrices && $retailChanged) {
                        $this->updateProductRetailPrice($supplierProduct, $retailMatch, $now);
                        $supplierProduct->product_price = (float) $retailMatch['price'];
                        $stats['retail_price_synced']++;
                    }
                    if ($supplierProduct->product_id) {
                        $stats['restored_from_archive'] += $this->restoreProductFromArchive((int) $supplierProduct->product_id, $now);
                        $this->refreshProductAvailability((int) $supplierProduct->product_id, $now);
                    }
                }

                if ($supplierProduct->product_id) {
                    $changedProductIds[(int) $supplierProduct->product_id] = true;
                }

                $stats['updated']++;
                if (($retailMatch['price'] ?? null) !== null) {
                    $stats['retail_price_suggested']++;
                } else {
                    $stats['retail_price_missing']++;
                }
                $this->addReportRow($row, $match, $suspiciousRetailJump
                    ? 'supplier_cost_stock_updated_retail_suspicious_jump'
                    : ($syncRetailPrices && $retailChanged ? 'supplier_cost_stock_retail_updated' : 'supplier_cost_stock_updated'));
            } catch (\Throwable $e) {
                $stats['errors']++;
                $this->addReportRow($row, ['reason' => $e->getMessage()], 'error');
            }
        }

        if ($syncRetailPrices) {
            foreach ($supplierProducts as $supplierProduct) {
                $retailMatch = $this->matchRetailForSupplierProduct($supplierProduct, $retailIndexes);
                if (! $this->isStandaloneRetailMatchConfident($supplierProduct, $retailMatch)) {
                    continue;
                }
                if (! $this->retailRowFitsCard($supplierProduct, $retailMatch)) {
                    $stats['retail_price_skipped_other_model']++;
                    [$cardOnly, $rowOnly] = $this->modelTokenDifference($supplierProduct, $retailMatch);
                    $this->line(sprintf('audit.bania_links.blocked=%d:%d:%s:%s~%s', $supplierProduct->id, (int) $supplierProduct->product_id,
                        Str::slug(Str::limit((string) ($retailMatch['name'] ?? ''), 70, '')) ?: 'none', Str::slug(implode(' ', $cardOnly)), Str::slug(implode(' ', $rowOnly))));

                    continue;
                }

                $repairArticle = $repairSupplierArticles
                    && ($retailMatch['match_type'] ?? '') === 'retail_title_exact'
                    && $this->canRepairSupplierArticle((int) $supplier->id, $supplierProduct, [
                        'article' => $retailMatch['article'] ?? '',
                        'norm_article' => $retailMatch['norm_article'] ?? '',
                    ]);
                $retailChanged = $this->hasRetailPriceChange($supplierProduct, $retailMatch);

                if ($this->isSuspiciousRetailPriceJump($supplierProduct, $retailMatch)) {
                    $stats['retail_price_skipped_suspicious_jump']++;

                    continue;
                }

                if (! $retailChanged && ! $repairArticle) {
                    if (! $dryRun) {
                        $this->updateProductRetailPrice($supplierProduct, $retailMatch, $now);
                    }

                    continue;
                }

                if (! $dryRun) {
                    if ($retailChanged) {
                        $this->updateProductRetailPrice($supplierProduct, $retailMatch, $now);
                        $supplierProduct->product_price = (float) $retailMatch['price'];
                        $stats['retail_price_synced']++;
                        $stats['retail_only_synced']++;
                    }
                    if ($repairArticle) {
                        DB::table('supplier_products')->where('id', $supplierProduct->id)->update([
                            'supplier_article' => trim((string) ($retailMatch['article'] ?? '')),
                            'supplier_article_normalized' => (string) ($retailMatch['norm_article'] ?? ''),
                            'supplier_article_compact' => (string) ($retailMatch['norm_article'] ?? ''),
                            'updated_at' => $now,
                        ]);
                        $stats['supplier_article_repaired']++;
                    }
                }
            }
        }

        $markMissingOutOfStock = (bool) $this->option('mark-missing-out-of-stock');
        $archiveMissingProducts = (bool) $this->option('archive-missing-products');

        if ($markMissingOutOfStock || $archiveMissingProducts) {
            foreach ($supplierProducts as $supplierProduct) {
                if (isset($matchedSupplierProductIds[(int) $supplierProduct->id])) {
                    continue;
                }

                if (! $dryRun) {
                    if ($markMissingOutOfStock && (bool) $supplierProduct->in_stock) {
                        DB::table('supplier_products')->where('id', $supplierProduct->id)->update([
                            'in_stock' => false,
                            'stock_quantity' => 0,
                            'stock_status' => 'out_of_stock',
                            'stock_text' => 'missing from BANIA Google price list',
                            'last_stock_synced_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }

                    if ($supplierProduct->product_id) {
                        if ($archiveMissingProducts) {
                            if ($this->archiveProductIfOnlyBania((int) $supplierProduct->product_id, (int) $supplierProduct->id, $now)) {
                                $stats['missing_archived']++;
                            } else {
                                $stats['missing_kept_other_suppliers']++;
                            }
                        }
                        $this->refreshProductAvailability((int) $supplierProduct->product_id, $now);
                    }
                }

                if ($supplierProduct->product_id) {
                    $changedProductIds[(int) $supplierProduct->product_id] = true;
                }
                $stats['missing_marked_out_of_stock']++;
                $this->addReportRowFromSupplierProduct($supplierProduct, 'missing_marked_out_of_stock');
            }
        }

        $this->writeReports();

        $this->table(['metric', 'count'], array_map(
            fn (string $key, int $value) => [$key, $value],
            array_keys($stats),
            $stats
        ));

        $this->info('Products with recalculated availability: '.count($changedProductIds));
        $this->info(sprintf('BANIA supplier_products in allowed sync scope: %d of %d', count($supplierProducts), $supplierProductsTotal));
        $this->warn($syncRetailPrices
            ? 'products.price may be updated only from the BANIA retail price list. The wholesale price-list column "OPT with VAT" remains supplier purchase cost.'
            : 'products.price was not updated. Use --sync-retail-prices to apply confirmed BANIA retail price-list values.');

        foreach (['price_rows', 'matched', 'updated', 'unchanged', 'cost_above_retail_stock_closed', 'recently_confirmed_skipped', 'errors'] as $key) {
            $this->line("metric.bania_sync.{$key}={$stats[$key]}");
        }

        if (! $dryRun && ! $limit && $stats['errors'] === 0) {
            Cache::forever(self::APPLIED_STOCK_KEY, ['hash' => $stockFingerprint, 'at' => now()->toIso8601String()]);
        }

        return $stats['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** What the stock run applies — not the export bytes, which Google may rebuild for the same data. */
    private function stockFingerprint(array $rows): string
    {
        return hash('sha256', json_encode(array_map(
            fn (array $row): array => [$row['name'], $row['article'], $row['price'], $row['stock_text']],
            $rows
        ), JSON_UNESCAPED_UNICODE));
    }

    private function unchangedStockReason(string $fingerprint): ?string
    {
        $applied = Cache::get(self::APPLIED_STOCK_KEY);
        if (! is_array($applied) || ($applied['hash'] ?? null) !== $fingerprint || empty($applied['at'])) {
            return null;
        }
        $at = \Illuminate\Support\Carbon::parse($applied['at']);
        if ($at->lt(now()->subHours(self::RECONFIRM_AFTER_HOURS))) {
            return null;
        }

        return 'the stock rows are the same as applied at '.$at->timezone('Europe/Minsk')->format('d.m.Y H:i');
    }

    private function recentlyConfirmed(object $supplierProduct, $now): bool
    {
        $at = $supplierProduct->last_stock_synced_at ?? null;

        return $at !== null && \Illuminate\Support\Carbon::parse($at)->gte($now->copy()->subHours(self::RECONFIRM_AFTER_HOURS));
    }

    /** Presence only: the supplier cost and the cost observation date stay as they were. */
    private function closeSupplierStock(object $supplierProduct, array $row, $now): void
    {
        DB::table('supplier_products')->where('id', $supplierProduct->id)->update([
            'in_stock' => false,
            'stock_quantity' => 0,
            'stock_status' => $row['stock_status'],
            'stock_text' => $row['stock_text'] !== '' ? $row['stock_text'] : null,
            'last_stock_synced_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function resolvePriceFile(): ?string
    {
        $priceFile = $this->option('price-file');
        if ($priceFile) {
            return (string) $priceFile;
        }

        $url = $this->folderWorkbookUrl(self::STOCK_WORKBOOK_NAME)
            ?: (string) ($this->option('sheet-url') ?: self::DEFAULT_SHEET_URL);

        return $this->downloadGoogleSheet($url, self::CACHE_PATH, 'Google wholesale price list');
    }

    private function resolveRetailPriceFile(): ?string
    {
        $priceFile = $this->option('retail-price-file');
        if ($priceFile) {
            return (string) $priceFile;
        }

        $url = $this->folderWorkbookUrl(self::RETAIL_WORKBOOK_NAME)
            ?: (string) ($this->option('retail-sheet-url') ?: self::DEFAULT_RETAIL_SHEET_URL);

        return $this->downloadGoogleSheet($url, self::RETAIL_CACHE_PATH, 'Google retail price list');
    }

    private function folderWorkbookUrl(string $expectedName): ?string
    {
        $folderUrl = $this->option('folder-url');
        if ($folderUrl === null) {
            return null;
        }

        if ($this->driveFolderWorkbookUrls === []) {
            $folderUrl = trim((string) $folderUrl) ?: self::DEFAULT_FOLDER_URL;
            if (! preg_match('#/folders/([a-zA-Z0-9_-]+)#', $folderUrl, $matches)) {
                throw new \RuntimeException('Invalid BANIA Google Drive folder URL.');
            }

            $folderId = $matches[1];
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => "User-Agent: Mozilla/5.0 (compatible; KotlovBot/1.0)\r\nAccept: text/html,*/*",
                    'timeout' => 45,
                    'follow_location' => 1,
                    'max_redirects' => 10,
                ],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            $html = @file_get_contents("https://drive.google.com/drive/folders/{$folderId}", false, $context);
            if ($html === false || $html === '') {
                throw new \RuntimeException('Could not read the BANIA Google Drive folder.');
            }

            $this->driveFolderWorkbookUrls = $this->parseDriveFolderWorkbookUrls($html, $folderId);
        }

        $key = mb_strtolower($expectedName);
        $urls = $this->driveFolderWorkbookUrls[$key] ?? [];
        if (count($urls) !== 1) {
            throw new \RuntimeException(sprintf(
                'Expected exactly one "%s" in the BANIA Drive folder; found %d.',
                $expectedName,
                count($urls)
            ));
        }

        $this->line("Using BANIA Drive workbook: {$expectedName}");

        return $urls[0];
    }

    /** @return array<string,array<int,string>> */
    private function parseDriveFolderWorkbookUrls(string $html, string $folderId): array
    {
        $payload = $html;
        if (preg_match("/window\\['_DRIVE_ivd'\\]\\s*=\\s*'([^']+)'/s", $html, $matches)) {
            $payload = stripcslashes($matches[1]);
        }

        preg_match_all(
            '/\\["([a-zA-Z0-9_-]{20,})",\\["'.preg_quote($folderId, '/').'"\\],"([^"]+\\.(?:xls|xlsx))","application\\/(?:vnd\\.ms-excel|vnd\\.openxmlformats-officedocument\\.spreadsheetml\\.sheet)"/u',
            $payload,
            $matches,
            PREG_SET_ORDER
        );

        $result = [];
        foreach ($matches as $match) {
            $name = stripcslashes($match[2]);
            $result[mb_strtolower($name)][] = "https://docs.google.com/spreadsheets/d/{$match[1]}/edit?rtpof=true&sd=true";
        }

        return $result;
    }

    private function downloadGoogleSheet(string $url, string $cachePath, string $label): string
    {
        $exportUrl = $this->toExportUrl($url);
        $path = storage_path('app/'.$cachePath);
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => implode("\r\n", [
                    'User-Agent: Mozilla/5.0 (compatible; KotlovBot/1.0)',
                    'Accept: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,*/*',
                ]),
                'timeout' => 45,
                'follow_location' => 1,
                'max_redirects' => 10,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        try {
            $content = @file_get_contents($exportUrl, false, $context);
            if ($content === false || strlen($content) < 1000) {
                throw new \RuntimeException('Could not download Google Sheet export.');
            }

            if (str_starts_with(ltrim($content), '<') || stripos($content, '<html') !== false) {
                throw new \RuntimeException('Google Sheet export returned HTML instead of XLSX.');
            }

            $tmpPath = $path.'.download.xlsx';
            file_put_contents($tmpPath, $content);

            try {
                $this->assertReadableSpreadsheet($tmpPath);
            } catch (\Throwable $e) {
                @unlink($tmpPath);
                throw new \RuntimeException('Google Sheet export is not a readable XLSX: '.$e->getMessage());
            }

            rename($tmpPath, $path);
            $this->line('Downloaded '.$label.': '.$path);

            return $path;
        } catch (\Throwable $e) {
            // A previous cache is useful for an explicit audit (--price-file), never proof of today's stock.
            throw $e;
        }
    }

    private function assertReadableSpreadsheet(string $path): void
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $spreadsheet->disconnectWorksheets();
    }

    private function toExportUrl(string $url): string
    {
        $parts = parse_url($url);
        parse_str((string) ($parts['query'] ?? ''), $query);

        // Extract gid from query string first, then from fragment (Google Sheets puts it in both)
        $gid = $query['gid'] ?? null;
        if (! $gid && ! empty($parts['fragment'])) {
            parse_str((string) $parts['fragment'], $fragment);
            $gid = $fragment['gid'] ?? null;
        }

        if (str_contains($url, '/export?')) {
            $query['format'] = 'xlsx';
            if ($gid) {
                $query['gid'] = $gid;
            }

            return sprintf(
                '%s://%s%s?%s',
                $parts['scheme'] ?? 'https',
                $parts['host'] ?? 'docs.google.com',
                $parts['path'] ?? '',
                http_build_query($query)
            );
        }

        if (! preg_match('~/spreadsheets/d/([^/]+)~', $url, $matches)) {
            return $url;
        }

        $exportUrl = sprintf('https://docs.google.com/spreadsheets/d/%s/export?format=xlsx', $matches[1]);
        if ($gid) {
            $exportUrl .= '&gid='.urlencode((string) $gid);
        }

        return $exportUrl;
    }

    private function readPriceRows(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $sheet = $spreadsheet->getActiveSheet();
        $rawRows = $sheet->toArray(null, true, true, false);

        $rows = [];

        foreach ($rawRows as $index => $row) {
            $name = $this->cell($row, 0);
            $article = $this->cell($row, 2);
            $price = $this->parseMoney($this->cell($row, 5));
            $stockText = $this->cell($row, 6);

            if ($index < 5 || $name === '' || str_contains(mb_strtolower($name), 'номенклатура')) {
                continue;
            }

            $normalizedName = $this->normalizeName($name);
            if ($normalizedName === '') {
                continue;
            }

            $rows[] = [
                'row' => $index + 1,
                'name' => $name,
                'article' => $article,
                'norm_article' => $this->normalizeArticle($article),
                'price' => $price,
                'stock_text' => $stockText,
                'stock_status' => $this->stockStatus($stockText),
                'normalized_name' => $normalizedName,
            ];
        }

        return $this->removeDuplicateArticleRows($rows, 'price');
    }

    private function readRetailRows(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($path);
        $sheet = $spreadsheet->getActiveSheet();
        $rawRows = $sheet->toArray(null, true, true, false);

        $rows = [];

        foreach ($rawRows as $index => $row) {
            if ($index < 3) {
                continue;
            }

            $parsed = $this->parseRetailRow($row, $index + 1);
            if (! $parsed) {
                continue;
            }

            $rows[] = $parsed;
        }

        return $this->removeDuplicateArticleRows($rows, 'retail');
    }

    private function removeDuplicateArticleRows(array $rows, string $source): array
    {
        $counts = [];
        foreach ($rows as $row) {
            $article = (string) ($row['norm_article'] ?? '');
            if ($article !== '') {
                $counts[$article] = ($counts[$article] ?? 0) + 1;
            }
        }

        $duplicates = array_filter($counts, fn (int $count): bool => $count > 1);
        if ($source === 'price') {
            $this->duplicatePriceArticlesSkipped = count($duplicates);
            $this->duplicatePriceArticles = array_fill_keys(array_keys($duplicates), true);
        } else {
            $this->duplicateRetailArticlesSkipped = count($duplicates);
        }

        if ($duplicates === []) {
            return $rows;
        }

        $this->warn(sprintf(
            '%s workbook: skipped every row for %d duplicate article(s).',
            ucfirst($source),
            count($duplicates)
        ));

        return array_values(array_filter($rows, function (array $row) use ($duplicates): bool {
            $article = (string) ($row['norm_article'] ?? '');

            return $article === '' || ! isset($duplicates[$article]);
        }));
    }

    private function parseRetailRow(array $row, int $rowNumber): ?array
    {
        $cells = array_values(array_map(fn ($value): string => trim((string) $value), $row));
        $joined = mb_strtolower(implode(' ', $cells));
        if ($joined === '' || str_contains($joined, 'номенклатура') || str_contains($joined, 'рознич')) {
            return null;
        }

        $name = $this->cell($cells, 0);
        if ($name === '') {
            $name = $this->firstTextCell($cells);
        }

        // The supplier's RRP workbook has a stable layout: A=name,
        // B=article, C=unit, D=RRP. Never infer an article from another
        // numeric cell: doing so can turn the RRP itself into a false SKU.
        $article = $this->cell($cells, 1);
        $price = $this->parseMoney($this->cell($cells, 3));
        $normalizedName = $this->normalizeName($name);
        if ($normalizedName === '' || $price === null || $price <= 0) {
            return null;
        }

        return [
            'row' => $rowNumber,
            'name' => $name,
            'article' => $article,
            'norm_article' => $this->normalizeArticle($article),
            'price' => $price,
            'normalized_name' => $normalizedName,
        ];
    }

    private function buildRetailIndexes(array $rows): array
    {
        $byArticle = [];
        foreach ($rows as $row) {
            if ($row['norm_article'] !== '') {
                $byArticle[$row['norm_article']][] = $row;
            }
        }

        return ['article' => $byArticle, 'rows' => $rows];
    }

    private function loadBaniaSupplierProducts(int $supplierId): array
    {
        return DB::table('supplier_products as sp')
            ->leftJoin('products as p', 'p.id', '=', 'sp.product_id')
            ->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('sp.supplier_id', $supplierId)
            ->select([
                'sp.id',
                'sp.product_id',
                'sp.product_sku',
                'sp.supplier_article',
                'sp.supplier_article_normalized',
                'sp.supplier_name',
                'sp.source_url',
                'sp.price',
                'sp.price_byn',
                'sp.in_stock',
                'sp.stock_quantity',
                'sp.stock_status',
                'sp.stock_text',
                'sp.last_stock_synced_at',
                'sp.raw',
                'p.sku as catalog_product_sku',
                'p.name as product_name',
                'p.price as product_price',
                'p.in_stock as product_in_stock',
                'b.name as brand_name',
                'c.slug as category_slug',
                'c.name as category_name',
            ])
            ->get()
            ->all();
    }

    private function buildIndexes(array $supplierProducts): array
    {
        $byArticle = [];
        foreach ($supplierProducts as $supplierProduct) {
            foreach ([$supplierProduct->supplier_article_normalized, $supplierProduct->supplier_article] as $article) {
                $norm = $this->normalizeArticle((string) $article);
                if ($norm === '') {
                    continue;
                }
                $byArticle[$norm][(int) $supplierProduct->id] = $supplierProduct;
            }
        }

        return ['article' => array_map('array_values', $byArticle)];
    }

    private function matchRow(array $row, array $indexes, array $supplierProducts): array
    {
        $identityCandidates = $this->exactIdentityCandidates($row, $supplierProducts);

        if ($row['norm_article'] !== '' && isset($indexes['article'][$row['norm_article']])) {
            $articleCandidates = $indexes['article'][$row['norm_article']];
            $best = $this->bestCandidate($row, $articleCandidates);
            if (count($articleCandidates) === 1 && $this->hasCompatibleProductIdentity($row, $best['supplier_product'])) {
                return [
                    'supplier_product' => $best['supplier_product'],
                    'match_type' => 'article',
                    'confidence' => $best['score'],
                    'reason' => '',
                ];
            }

            if (count($identityCandidates) === 1) {
                return [
                    'supplier_product' => $identityCandidates[0],
                    'match_type' => 'title_article_repair',
                    'confidence' => 100,
                    'reason' => 'unique exact title overrides a stale/conflicting catalogue article',
                ];
            }

            return [
                'action' => 'manual_review',
                'match_type' => count($articleCandidates) === 1 ? 'article_title_conflict' : 'article_ambiguous',
                'confidence' => $best['score'],
                'supplier_product' => $best['supplier_product'] ?? null,
                'reason' => count($articleCandidates) === 1
                    ? 'article matched but the catalogue model/variant title conflicts with the supplier row'
                    : 'article is linked to more than one BANIA supplier product',
            ];
        }

        if (count($identityCandidates) === 1) {
            return [
                'supplier_product' => $identityCandidates[0],
                'match_type' => 'title',
                'confidence' => 100,
                'reason' => '',
            ];
        }

        $best = $this->bestCandidate($row, $supplierProducts);

        if (count($identityCandidates) > 1) {
            return [
                'action' => 'manual_review',
                'match_type' => 'title_ambiguous',
                'confidence' => 100,
                'supplier_product' => $best['supplier_product'] ?? null,
                'reason' => 'exact normalized title belongs to more than one BANIA supplier product',
            ];
        }

        if ($best['score'] >= 72) {
            return [
                'action' => 'manual_review',
                'match_type' => 'title_possible',
                'confidence' => $best['score'],
                'supplier_product' => $best['supplier_product'],
                'reason' => 'similar title requires manual approval',
            ];
        }

        return [
            'action' => 'skipped_unrelated',
            'match_type' => 'not_found',
            'confidence' => $best['score'] ?? 0,
            'supplier_product' => $best['supplier_product'] ?? null,
            'reason' => 'no linked BANIA supplier product found',
        ];
    }

    private function exactIdentityCandidates(array $row, array $supplierProducts): array
    {
        $identity = $this->modelIdentity((string) ($row['name'] ?? ''));
        if ($identity === '') {
            return [];
        }

        return array_values(array_filter($supplierProducts, function (object $candidate) use ($identity, $row): bool {
            $sku = trim((string) ($candidate->catalog_product_sku ?? $candidate->product_sku ?? ''));
            $overrideArticle = self::ARTICLE_OVERRIDES_BY_SKU[$sku] ?? null;
            if ($overrideArticle !== null
                && $this->normalizeArticle($overrideArticle) === $this->normalizeArticle((string) ($row['norm_article'] ?? $row['article'] ?? ''))) {
                return true;
            }

            $name = trim((string) ($candidate->product_name ?? ''));
            if ($name === '') {
                $name = trim((string) ($candidate->supplier_name ?? ''));
            }

            return $name !== '' && $this->modelIdentity($name) === $identity;
        }));
    }

    private function hasCompatibleProductIdentity(array $row, ?object $supplierProduct): bool
    {
        if (! $supplierProduct) {
            return false;
        }

        $candidateName = trim((string) ($supplierProduct->product_name ?? ''));
        if ($candidateName === '') {
            $candidateName = trim((string) ($supplierProduct->supplier_name ?? ''));
        }

        if ($this->modelIdentity((string) ($row['name'] ?? '')) !== ''
            && $this->modelIdentity((string) ($row['name'] ?? '')) === $this->modelIdentity($candidateName)) {
            return true;
        }
        // Legacy cards often omit the frame material or have a title typo. A prior exact supplier
        // article AND full price-list identity may confirm them; the model conflict guard still applies.
        $previous = data_get(json_decode((string) ($supplierProduct->raw ?? ''), true), 'google_price_list', []);

        return $this->normalizeArticle((string) ($previous['article'] ?? '')) !== ''
            && $this->normalizeArticle((string) ($previous['article'] ?? '')) === (string) ($row['norm_article'] ?? '')
            && $this->modelIdentity((string) ($previous['name'] ?? '')) === $this->modelIdentity((string) ($row['name'] ?? ''))
            && $this->retailRowFitsCard($supplierProduct, $row);
    }

    /**
     * A row keeps feeding the card it was once linked to: its own article finds it in every price list.
     * When the supplier title names another model (e.g. «Мини-1» on the card «АОГТ 01»), the card
     * gets that model's cost and retail price.
     */
    private function auditLinks(int $supplierId): int
    {
        $rows = DB::table('supplier_products as sp')->join('products as p', 'p.id', '=', 'sp.product_id')
            ->where('sp.supplier_id', $supplierId)->where('p.is_archived', false)
            ->get(['sp.id', 'sp.product_id', 'sp.supplier_name', 'sp.price_byn', 'p.name', 'p.slug', 'p.price']);
        $stats = ['linked' => $rows->count(), 'differs' => 0];
        foreach ($rows as $row) {
            $supplierIdentity = $this->modelIdentity((string) $row->supplier_name);
            if ($supplierIdentity === '' || $supplierIdentity === $this->modelIdentity((string) $row->name)) {
                continue;
            }
            $stats['differs']++;
            $this->line(sprintf('audit.bania_links.differs=%d:%d:%s:%s:%s:%s', $row->id, $row->product_id,
                number_format((float) $row->price_byn, 2, '.', ''), number_format((float) $row->price, 2, '.', ''),
                Str::slug(Str::limit((string) $row->supplier_name, 70, '')) ?: 'none', Str::limit((string) $row->slug, 70, '')));
        }
        foreach ($stats as $key => $value) {
            $this->line("metric.bania_links.{$key}={$value}");
        }

        return self::SUCCESS;
    }

    /** Generic words of a stove or boiler title, not part of its model. */
    private const MODEL_STOP_WORDS = ['отопительная', 'отопительный', 'отопительное', 'твердотопливный', 'твердотопливная', 'электрический',
        'электрическая', 'котел', 'чугунная', 'чугунный', 'стальная', 'стальной', 'банная', 'банный'];

    /**
     * The retail row names the card's model, not another one
     * («Теплодар Kupper PRO 16» fits «Котел Kupper PRO 16-20»; «Везувий АОГТ 01» does not fit «Везувий Мини-1»).
     */
    private function retailRowFitsCard(object $supplierProduct, ?array $retailMatch): bool
    {
        $card = trim((string) ($supplierProduct->product_name ?? ''));
        $row = trim((string) ($retailMatch['name'] ?? ''));
        if ($card === '' || $row === '') {
            return true;
        }
        if (str_contains(mb_strtolower($card), 'двер') && str_contains(mb_strtolower($row), 'двер')) {
            // Legacy door titles use millimetres while the same factory article in the price list uses centimetres.
            $dimensions = fn (string $name): string => preg_replace_callback('/(\d{3,4})\s*[xх×*]\s*(\d{2,4})/ui',
                fn (array $m): string => (int) $m[1] >= 1000 && (int) $m[2] >= 100 && (int) $m[1] % 10 === 0 && (int) $m[2] % 10 === 0
                    ? ((int) $m[1] / 10).'x'.((int) $m[2] / 10) : $m[0], $name) ?? $name;
            $card = $dimensions($card);
            $row = $dimensions($row);
        }
        [$cardWords, $cardNumbers] = $this->modelTokens($card, (string) ($supplierProduct->brand_name ?? ''));
        [$rowWords, $rowNumbers] = $this->modelTokens($row, (string) ($supplierProduct->brand_name ?? ''));

        // Each side has a number the other lacks (Комфорт 100 / 70, Гейзер 2014 / 2016).
        $numbersClash = array_diff($cardNumbers, $rowNumbers) !== [] && array_diff($rowNumbers, $cardNumbers) !== [];
        // Each side has its own words and they share less than half of the card's (АОГТ / Мини, К412 топочная / каминная).
        $wordsClash = $cardWords !== [] && array_diff($cardWords, $rowWords) !== [] && array_diff($rowWords, $cardWords) !== []
            && count(array_intersect($cardWords, $rowWords)) * 2 < count($cardWords);

        return ! $numbersClash && ! $wordsClash;
    }

    /** @return array{0:list<string>,1:list<string>} model tokens only the card has, and only the retail row has */
    private function modelTokenDifference(object $supplierProduct, ?array $retailMatch): array
    {
        $brand = (string) ($supplierProduct->brand_name ?? '');
        $card = array_merge(...$this->modelTokens((string) ($supplierProduct->product_name ?? ''), $brand));
        $row = array_merge(...$this->modelTokens((string) ($retailMatch['name'] ?? ''), $brand));

        return [array_values(array_diff($card, $row)), array_values(array_diff($row, $card))];
    }

    /** @return array{0:list<string>,1:list<string>} model words and numbers, brand and generic words left out */
    private function modelTokens(string $name, string $brand): array
    {
        // «190x70» / «190 x 70» are two numbers; «B8» and «В8» are one model (Latin letters that look Cyrillic).
        $text = preg_replace('/(?<=\d)\s*[xх×*]\s*(?=\d)/u', ' ', $this->normalizeText($name)) ?? '';
        $text = preg_replace_callback('/[a-zа-я]{1,3}(?=\d)|(?<=\d)[a-zа-я]{1,2}/u', fn ($m) => strtr($m[0], ['a' => 'а', 'b' => 'в', 'c' => 'с',
            'e' => 'е', 'h' => 'н', 'k' => 'к', 'm' => 'м', 'o' => 'о', 'p' => 'р', 't' => 'т', 'x' => 'х', 'y' => 'у']), $text) ?? $text;
        $text = $this->normalizeName($text);
        $skip = array_merge(self::MODEL_STOP_WORDS, array_filter(explode(' ', $this->normalizeBrand($brand))));
        $words = [];
        $numbers = [];
        foreach (preg_split('/\s+/u', $text) ?: [] as $token) {
            if ($token === '' || in_array($token, $skip, true)) {
                continue;
            }
            if (preg_match('/^\d+$/', $token)) {
                $numbers[] = ltrim($token, '0') ?: '0';
            } else {
                $words[] = $token;
            }
        }

        return [array_values(array_unique($words)), array_values(array_unique($numbers))];
    }

    /** @param list<int> $productIds */
    private function unlinkMismatched(int $supplierId, array $productIds, bool $apply): int
    {
        $rows = DB::table('supplier_products as sp')->join('products as p', 'p.id', '=', 'sp.product_id')
            ->where('sp.supplier_id', $supplierId)->whereIn('sp.product_id', $productIds)
            ->get(['sp.id', 'sp.product_id', 'sp.supplier_name', 'p.name']);
        $stats = ['rows' => $rows->count(), 'unlinked' => 0, 'approvals_revoked' => 0];
        foreach ($rows as $row) {
            if ($this->modelIdentity((string) $row->supplier_name) === $this->modelIdentity((string) $row->name)) {
                continue;
            }
            $this->line(sprintf('audit.bania_links.unlink=%d:%d', $row->id, $row->product_id));
            if (! $apply) {
                continue;
            }
            DB::transaction(function () use ($row, &$stats): void {
                DB::table('supplier_products')->where('id', $row->id)->update(['product_id' => null, 'product_sku' => null, 'updated_at' => now()]);
                $stats['approvals_revoked'] += SupplierReviewDecision::query()->where('supplier_code', self::SUPPLIER_CODE)
                    ->where('decision', SupplierReviewDecision::DECISION_LINK)->where('supplier_product_id', $row->id)
                    ->where('product_id', $row->product_id)
                    ->update(['status' => SupplierReviewDecision::STATUS_FAILED, 'error' => 'Строка прайса другой модели — отвязана']);
                $stats['unlinked']++;
            });
            $this->refreshProductAvailability((int) $row->product_id, now());
        }
        foreach ($stats as $key => $value) {
            $this->line("metric.bania_links.{$key}={$value}");
        }

        return self::SUCCESS;
    }

    /**
     * A card left without its BANIA row gets the free row (no card yet) of exactly its model.
     *
     * @param  list<int>  $productIds
     */
    private function relinkOwnModel(int $supplierId, array $productIds, bool $apply, array $retailIndexes): int
    {
        $free = DB::table('supplier_products')->where('supplier_id', $supplierId)->whereNull('product_id')->get(['id', 'supplier_name']);
        $products = DB::table('products as p')->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')->whereIn('p.id', $productIds)
            ->get(['p.id', 'p.name', 'p.name as product_name', 'p.sku', 'b.name as brand_name']);
        $stats = ['cards' => $products->count(), 'linked' => 0, 'retail_only' => 0, 'none' => 0, 'many' => 0];
        foreach ($products as $product) {
            $identity = $this->modelIdentity((string) $product->name);
            $rows = $free->filter(fn ($row) => $identity !== '' && $this->modelIdentity((string) $row->supplier_name) === $identity)->values();
            $retail = $rows->isEmpty() ? $this->ownRetailRows($product, $retailIndexes) : [];
            if ($rows->isEmpty() && count($retail) === 1 && ($retail[0]['norm_article'] ?? '') !== '') {
                // Only the retail list has the model: a retail-only row (no cost), like Теплошоп's.
                $stats['retail_only']++;
                $this->line(sprintf('audit.bania_links.relink=%d:0:9', $product->id));
                if ($apply) {
                    $this->createRetailOnlyRow($supplierId, $product, $retail[0]);
                }

                continue;
            }
            if ($rows->count() !== 1) {
                $stats[$rows->isEmpty() ? 'none' : 'many']++;
                $this->line(sprintf('audit.bania_links.relink=%d:0:%d', $product->id, $rows->count()));

                continue;
            }
            $stats['linked']++;
            $this->line(sprintf('audit.bania_links.relink=%d:%d:1', $product->id, $rows[0]->id));
            if ($apply) {
                DB::table('supplier_products')->where('id', $rows[0]->id)->update(['product_id' => $product->id, 'product_sku' => $product->sku, 'updated_at' => now()]);
                $this->refreshProductAvailability((int) $product->id, now());
            }
        }
        foreach ($stats as $key => $value) {
            $this->line("metric.bania_links.relink_{$key}={$value}");
        }

        return self::SUCCESS;
    }

    /** @return list<array<string,mixed>> retail rows naming exactly the card's model */
    private function ownRetailRows(object $product, array $retailIndexes): array
    {
        $tokens = function (string $name) use ($product): array {
            $all = array_merge(...$this->modelTokens($name, (string) ($product->brand_name ?? '')));
            sort($all);

            return $all;
        };
        $card = $tokens((string) $product->product_name);
        // The same model words and numbers first («Комфорт 100 ДТ-3» is not «Комфорт 100 ДТ-3С»), a close title after.
        $exact = array_values(array_filter($retailIndexes['rows'] ?? [], fn (array $row) => $card !== [] && $tokens((string) ($row['name'] ?? '')) === $card));
        if ($exact !== []) {
            return $exact;
        }

        return array_values(array_filter($retailIndexes['rows'] ?? [], function (array $row) use ($product): bool {
            $reverse = (object) ['product_name' => (string) ($row['name'] ?? ''), 'brand_name' => $product->brand_name];

            return $this->retailRowFitsCard($product, $row) && $this->retailRowFitsCard($reverse, ['name' => $product->product_name]);
        }));
    }

    private function createRetailOnlyRow(int $supplierId, object $product, array $retail): void
    {
        SupplierProduct::query()->updateOrCreate([
            'supplier_id' => $supplierId,
            'supplier_article_normalized' => (string) $retail['norm_article'],
        ], [
            'product_id' => $product->id,
            'product_sku' => $product->sku,
            'supplier_article' => trim((string) ($retail['article'] ?? '')) ?: (string) $retail['norm_article'],
            'supplier_article_compact' => (string) $retail['norm_article'],
            'supplier_name' => (string) ($retail['name'] ?? ''),
            'price' => null,
            'price_byn' => null,
            'currency' => 'BYN',
            'currency_rate' => 1,
            'in_stock' => false,
            'stock_quantity' => null,
            'stock_status' => 'preorder',
            'stock_text' => 'Под заказ',
            'match_status' => 'matched',
            'match_confidence' => 'manual_price_list',
            'last_synced_at' => now(),
        ]);
        $this->refreshProductAvailability((int) $product->id, now());
    }

    /** @param list<int> $productIds */
    private function suggestRetail(array $productIds, array $retailIndexes): int
    {
        $products = DB::table('products as p')->leftJoin('brands as b', 'b.id', '=', 'p.brand_id')->whereIn('p.id', $productIds)
            ->get(['p.id', 'p.name as product_name', 'p.price', 'b.name as brand_name']);
        foreach ($products as $product) {
            $fits = $this->ownRetailRows($product, $retailIndexes);
            $this->line(sprintf('audit.bania_links.retail=%d:%s:%s:%d', $product->id, number_format((float) $product->price, 2, '.', ''),
                count($fits) === 1 ? number_format((float) ($fits[0]['price'] ?? 0), 2, '.', '') : '0', count($fits)));
        }

        return self::SUCCESS;
    }

    private function modelIdentity(string $value): string
    {
        $original = $value;
        if (array_key_exists($original, $this->modelIdentities)) {
            return $this->modelIdentities[$original];
        }
        $value = $this->normalizeName($value);
        $value = preg_replace(
            '/\b(везувий|чугунная|чугунный|чугунное|стальная|стальной|стальное|отопительная|отопительный|отопительное)\b/u',
            ' ',
            $value
        ) ?? $value;
        // Supplier and catalogue titles frequently differ only as "-16В" vs
        // "-16 В". Whitespace is non-semantic for exact identity. Normalize
        // the common Latin C typo in Russian model codes such as ДТ-3C too.
        $value = preg_replace('/(?<=\d)c(?=\s|$)/u', 'с', $value) ?? $value;
        $value = preg_replace('/\s+/u', '', $value) ?? $value;

        return $this->modelIdentities[$original] = trim($value);
    }

    private function matchRetailForPriceRow(array $row, array $indexes, ?object $supplierProduct = null): ?array
    {
        $articles = array_values(array_filter(array_unique([
            $this->normalizeArticle((string) ($row['norm_article'] ?? '')),
            $this->normalizeArticle((string) ($row['article'] ?? '')),
        ])));

        foreach ($articles as $article) {
            $candidates = $indexes['article'][$article] ?? [];
            if ($candidates === []) {
                continue;
            }

            $best = null;
            $bestScore = 0;
            foreach ($candidates as $candidate) {
                $score = $this->candidateScore((string) ($row['normalized_name'] ?? ''), (string) $candidate['normalized_name']);
                if ($score > $bestScore) {
                    $best = $candidate;
                    $bestScore = $score;
                }
            }

            if ($best) {
                return $best + [
                    'match_type' => 'retail_price_article',
                    'confidence' => max($bestScore, 95),
                ];
            }
        }

        return $supplierProduct ? $this->matchRetailForSupplierProduct($supplierProduct, $indexes) : null;
    }

    private function matchRetailForSupplierProduct(object $supplierProduct, array $indexes): ?array
    {
        $articles = array_values(array_filter(array_unique([
            $this->normalizeArticle((string) ($supplierProduct->supplier_article_normalized ?? '')),
            $this->normalizeArticle((string) ($supplierProduct->supplier_article ?? '')),
        ])));

        $candidates = [];
        foreach ($articles as $article) {
            foreach ($indexes['article'][$article] ?? [] as $row) {
                $candidates[] = $row + ['match_type' => 'retail_article'];
            }
        }

        $identities = $this->supplierProductIdentities($supplierProduct);
        $exactTitleCandidates = array_values(array_filter(
            $indexes['rows'] ?? [],
            fn (array $candidate): bool => in_array($this->modelIdentity((string) ($candidate['name'] ?? '')), $identities, true)
        ));
        if (count($exactTitleCandidates) === 1) {
            $titleMatch = $exactTitleCandidates[0];
            $sameArticle = count($candidates) === 1
                && (string) ($candidates[0]['norm_article'] ?? '') === (string) ($titleMatch['norm_article'] ?? '');

            return array_merge($titleMatch, [
                'match_type' => $sameArticle ? 'retail_article_exact' : 'retail_title_exact',
                'confidence' => 100,
            ]);
        }

        if (count($candidates) === 1) {
            $candidateArticle = (string) ($candidates[0]['norm_article'] ?? '');
            if ($candidateArticle !== '' && isset($this->duplicatePriceArticles[$candidateArticle])) {
                return null;
            }

            return array_merge($candidates[0], [
                'match_type' => 'retail_article_exact',
                'confidence' => 100,
            ]);
        }

        if ($candidates === []) {
            $candidates = array_map(
                fn (array $row): array => $row + ['match_type' => 'retail_title'],
                $indexes['rows'] ?? []
            );
        }

        $needle = $this->normalizeName(trim((string) ($supplierProduct->supplier_name ?? '').' '.(string) ($supplierProduct->product_name ?? '')));
        $best = null;
        $bestScore = 0;

        foreach ($candidates as $candidate) {
            $score = $this->candidateScore($needle, (string) $candidate['normalized_name']);
            if (($candidate['match_type'] ?? '') === 'retail_article') {
                $score = max($score, 85);
            }

            if ($score > $bestScore) {
                $best = $candidate;
                $bestScore = $score;
            }
        }

        if (! $best || $bestScore < 72) {
            return null;
        }

        return $best + ['confidence' => $bestScore];
    }

    private function supplierProductIdentities(object $supplierProduct): array
    {
        $name = trim((string) ($supplierProduct->product_name ?? ''));
        if ($name === '') {
            $name = trim((string) ($supplierProduct->supplier_name ?? ''));
        }

        $identity = $this->modelIdentity($name);

        return $identity === '' ? [] : [$identity];
    }

    private function isStandaloneRetailMatchConfident(object $supplierProduct, ?array $retailMatch): bool
    {
        if (! $supplierProduct->product_id || ! $retailMatch || empty($retailMatch['price'])) {
            return false;
        }

        return in_array((string) ($retailMatch['match_type'] ?? ''), [
            'retail_article_exact',
            'retail_title_exact',
        ], true);
    }

    private function bestCandidate(array $row, array $candidates): array
    {
        $best = ['supplier_product' => null, 'score' => 0];
        foreach ($candidates as $candidate) {
            $score = max(
                $this->candidateScore($row['normalized_name'], (string) $candidate->supplier_name),
                $this->candidateScore($row['normalized_name'], (string) $candidate->product_name)
            );

            if ($score > $best['score']) {
                $best = ['supplier_product' => $candidate, 'score' => $score];
            }
        }

        return $best;
    }

    private function needsSupplierCostRepair(?object $supplierProduct): bool
    {
        if (! $supplierProduct || $supplierProduct->price_byn === null || $supplierProduct->product_price === null) {
            return false;
        }

        return abs((float) $supplierProduct->price_byn - (float) $supplierProduct->product_price) < 0.01;
    }

    private function supplierCostAboveRetail(object $supplierProduct, float $newSupplierCost, ?float $suggestedRetailPrice = null): bool
    {
        if ($newSupplierCost <= 0 || $supplierProduct->product_price === null) {
            return false;
        }

        $retail = (float) $supplierProduct->product_price;
        if ($retail <= 0) {
            return false;
        }

        if ($suggestedRetailPrice !== null && $suggestedRetailPrice >= $newSupplierCost - 0.01) {
            return false;
        }

        return $newSupplierCost > $retail + 0.01;
    }

    private function hasRetailPriceChange(object $supplierProduct, ?array $retailMatch): bool
    {
        if (! $retailMatch || ! $supplierProduct->product_id || empty($retailMatch['price'])) {
            return false;
        }

        $newRetail = (float) $retailMatch['price'];
        if ($newRetail <= 0) {
            return false;
        }

        $oldRetail = $supplierProduct->product_price !== null ? (float) $supplierProduct->product_price : null;

        return $oldRetail === null || abs($oldRetail - $newRetail) > 0.01;
    }

    private function isSuspiciousRetailPriceJump(object $supplierProduct, ?array $retailMatch): bool
    {
        if (! $retailMatch || ! $supplierProduct->product_id || empty($retailMatch['price'])) {
            return false;
        }

        $current = $supplierProduct->product_price !== null ? (float) $supplierProduct->product_price : null;
        $proposed = (float) $retailMatch['price'];
        if ($current === null || $current <= 0 || $proposed <= 0) {
            return false;
        }

        return $proposed >= $current * 4 || $current >= $proposed * 4;
    }

    private function updateProductRetailPrice(object $supplierProduct, array $retailMatch, $now): void
    {
        if (! $supplierProduct->product_id || empty($retailMatch['price'])) {
            return;
        }

        DB::table('products')->where('id', $supplierProduct->product_id)->update([
            'price' => $retailMatch['price'],
            'updated_at' => $now,
        ]);
        app(BaniaOfferFreshness::class)->confirmRetail((int) $supplierProduct->id);
    }

    private function retailPriceAction(?object $supplierProduct, ?array $retailMatch): string
    {
        if (! $supplierProduct || ! $supplierProduct->product_id) {
            return 'retail_skipped_no_product';
        }

        if (! $retailMatch || empty($retailMatch['price'])) {
            return 'retail_price_missing';
        }

        $newRetail = (float) $retailMatch['price'];
        $oldRetail = $supplierProduct->product_price !== null ? (float) $supplierProduct->product_price : null;
        $supplierCost = $supplierProduct->price_byn !== null ? (float) $supplierProduct->price_byn : null;

        if ($supplierCost !== null && $oldRetail !== null && $oldRetail < $supplierCost - 0.01) {
            return 'retail_current_below_cost';
        }

        if ($oldRetail !== null && abs($oldRetail - $newRetail) <= 0.01) {
            return 'retail_price_unchanged';
        }

        return 'retail_price_can_sync';
    }

    private function canRepairSaunaStoveCostByTitle(array $row, array $best): bool
    {
        $supplierProduct = $best['supplier_product'] ?? null;
        if (! $this->needsSupplierCostRepair($supplierProduct) || ! $this->isSaunaStoveSupplierProduct($supplierProduct)) {
            return false;
        }

        $raw = json_decode((string) ($supplierProduct->raw ?? ''), true);
        if (is_array($raw) && ! empty($raw['google_price_list'])) {
            return false;
        }

        $priceNumbers = $this->modelNumbers((string) ($row['normalized_name'] ?? ''));
        $candidateNumbers = array_values(array_unique(array_merge(
            $this->modelNumbers($this->normalizeName((string) ($supplierProduct->supplier_name ?? ''))),
            $this->modelNumbers($this->normalizeName((string) ($supplierProduct->product_name ?? '')))
        )));

        if ($priceNumbers !== [] && $candidateNumbers !== [] && array_intersect($priceNumbers, $candidateNumbers) === []) {
            return false;
        }

        return true;
    }

    private function isSaunaStoveSupplierProduct(?object $supplierProduct): bool
    {
        if (! $supplierProduct) {
            return false;
        }

        return in_array((string) ($supplierProduct->category_slug ?? ''), [
            'drovyanye-pechi-dlya-bani',
            'pechi-dlya-bani',
            'dlya-bani',
            'bani-i-sauny',
            'elektrokamenki',
            'pechi-sauna',
            'pechi-kamenka',
        ], true);
    }

    private function candidateScore(string $priceName, string $candidateName): int
    {
        $candidateName = $this->normalizeName($candidateName);
        $score = $this->similarity($priceName, $candidateName);

        if ($this->hasDimensionConflict($priceName, $candidateName)) {
            return min($score, 45);
        }

        $priceNumbers = $this->modelNumbers($priceName);
        $candidateNumbers = $this->modelNumbers($candidateName);
        if ($priceNumbers !== [] && $candidateNumbers !== [] && array_intersect($priceNumbers, $candidateNumbers) === []) {
            return min($score, 70);
        }

        if ($this->hasQualifierConflict($priceName, $candidateName)) {
            return min($score, 78);
        }

        return $score;
    }

    private function hasDimensionConflict(string $left, string $right): bool
    {
        $leftDimensions = $this->extractDimensions($left);
        $rightDimensions = $this->extractDimensions($right);

        if ($leftDimensions === [] || $rightDimensions === []) {
            return false;
        }

        return $leftDimensions !== $rightDimensions;
    }

    private function extractDimensions(string $value): array
    {
        preg_match_all('/\b(\d{2,4})\s*[xх×]\s*(\d{2,4})\b/u', $value, $matches, PREG_SET_ORDER);

        $dimensions = [];
        foreach ($matches as $match) {
            $left = (int) ($match[1] ?? 0);
            $right = (int) ($match[2] ?? 0);

            if ($left <= 0 || $right <= 0) {
                continue;
            }

            $pair = [$left, $right];
            sort($pair);
            $dimensions[] = implode('x', $pair);
        }

        sort($dimensions);

        return array_values(array_unique($dimensions));
    }

    private function hasQualifierConflict(string $left, string $right): bool
    {
        foreach (['inox', 'стекл', 'бак', 'панорам', 'long', 'сетка', 'чугун', 'galaxy', 'heat', 'master'] as $token) {
            if (str_contains($left, $token) !== str_contains($right, $token)) {
                return true;
            }
        }

        return false;
    }

    private function modelNumbers(string $name): array
    {
        preg_match_all('/\b\d{1,3}(?:[.,]\d+)?\b/u', $name, $matches);
        $numbers = [];
        foreach ($matches[0] ?? [] as $match) {
            $number = (float) str_replace(',', '.', $match);
            if ($number > 0 && $number <= 100) {
                $numbers[] = (string) rtrim(rtrim((string) $number, '0'), '.');
            }
        }

        return array_values(array_unique($numbers));
    }

    private function updateSupplierProduct(object $supplierProduct, array $row, bool $inStock, $now, bool $repairArticle = false): void
    {
        $raw = json_decode((string) $supplierProduct->raw, true);
        if (! is_array($raw)) {
            $raw = [];
        }

        $raw['google_price_list'] = [
            'row' => $row['row'],
            'name' => $row['name'],
            'article' => $row['article'],
            'price_column' => 'OPT with VAT',
            'price_is_supplier_cost' => true,
            'stock_text' => $row['stock_text'],
        ];

        $updates = [
            'price' => $row['price'],
            'currency' => 'BYN',
            'currency_rate' => 1,
            'price_byn' => $row['price'],
            'in_stock' => $inStock,
            'stock_quantity' => $inStock ? null : 0,
            'stock_status' => $inStock ? 'available_without_quantity' : $row['stock_status'],
            'stock_text' => $row['stock_text'] !== '' ? $row['stock_text'] : null,
            'raw' => json_encode($raw, JSON_UNESCAPED_UNICODE),
            'last_stock_synced_at' => $now,
            'last_synced_at' => $now,
            'updated_at' => $now,
        ];

        if ($repairArticle) {
            $updates['supplier_article'] = trim((string) $row['article']);
            $updates['supplier_article_normalized'] = (string) $row['norm_article'];
            $updates['supplier_article_compact'] = (string) $row['norm_article'];
        }

        DB::table('supplier_products')->where('id', $supplierProduct->id)->update($updates);
    }

    private function hasSupplierProductChanges(object $supplierProduct, array $row, bool $newInStock, bool $repairArticle = false): bool
    {
        if ($repairArticle) {
            return true;
        }

        $oldPrice = $supplierProduct->price_byn !== null ? (float) $supplierProduct->price_byn : null;
        if ($oldPrice === null || abs($oldPrice - (float) $row['price']) > 0.01) {
            return true;
        }

        if ((bool) $supplierProduct->in_stock !== $newInStock) {
            return true;
        }

        return (string) $supplierProduct->stock_status !== ($newInStock ? 'available_without_quantity' : $row['stock_status'])
            || ($newInStock ? $supplierProduct->stock_quantity !== null : (int) $supplierProduct->stock_quantity !== 0);
    }

    private function supplierArticleDiffers(object $supplierProduct, array $row): bool
    {
        $newArticle = (string) ($row['norm_article'] ?? '');
        if ($newArticle === '') {
            return false;
        }

        return $newArticle !== $this->normalizeArticle((string) ($supplierProduct->supplier_article_normalized ?? $supplierProduct->supplier_article ?? ''));
    }

    private function canRepairSupplierArticle(int $supplierId, object $supplierProduct, array $row): bool
    {
        if (! $this->supplierArticleDiffers($supplierProduct, $row)) {
            return false;
        }

        $normalized = (string) ($row['norm_article'] ?? '');

        return ! DB::table('supplier_products')
            ->where('supplier_id', $supplierId)
            ->where('id', '<>', (int) $supplierProduct->id)
            ->where(function ($query) use ($normalized) {
                $query->where('supplier_article_normalized', $normalized)
                    ->orWhere('supplier_article', trim($normalized));
            })
            ->exists();
    }

    private function refreshProductAvailability(int $productId, $now): void
    {
        $inStock = DB::table('supplier_products as sp')
            ->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
            ->where('sp.product_id', $productId)
            ->where('s.is_active', true)
            ->where('sp.in_stock', true)
            ->exists();

        DB::table('products')->where('id', $productId)->update([
            'in_stock' => $inStock,
            'availability_status' => $inStock ? Product::AVAILABILITY_IN_STOCK : Product::AVAILABILITY_CHECK,
            'updated_at' => $now,
        ]);
        // The BANIA workbooks contain presence, not piece counts. Do not retain a fabricated card summary.
        $hasOtherOffer = DB::table('supplier_products as sp')->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
            ->where('sp.product_id', $productId)->where('s.code', '!=', self::SUPPLIER_CODE)->where('s.is_active', true)->exists();
        $hasIntegration = DB::table('integration_products')->where('product_id', $productId)->where('match_status', 'matched')->exists();
        if (! $hasOtherOffer && ! $hasIntegration) {
            DB::table('products')->where('id', $productId)->where('manual_stock_management', false)->update(['stock_qty' => null]);
        }
    }

    private function archiveProductIfOnlyBania(int $productId, int $baniaSupplierProductId, $now): bool
    {
        $hasOtherSupplierLinks = DB::table('supplier_products')
            ->where('product_id', $productId)
            ->where('id', '<>', $baniaSupplierProductId)
            ->exists();

        if ($hasOtherSupplierLinks) {
            return false;
        }

        return DB::table('products')->where('id', $productId)->update([
            'is_archived' => true,
            'is_active' => false,
            'in_stock' => false,
            'availability_status' => Product::AVAILABILITY_CHECK,
            'updated_at' => $now,
        ]) > 0;
    }

    private function restoreProductFromArchive(int $productId, $now): int
    {
        return DB::table('products')
            ->where('id', $productId)
            ->where('is_archived', true)
            ->update([
                'is_archived' => false,
                'is_active' => true,
                'updated_at' => $now,
            ]);
    }

    private function createMissingProductFromPriceRow(array $row, array $retailIndexes, int $supplierId, bool $dryRun, $now): array
    {
        $this->addPriceListCreateRow($row, null, 'create_missing_skipped_auto_disabled', '', '', 'BANIA automatic product creation is disabled; review manually.');

        return ['stat' => 'create_missing_skipped_auto_disabled'];

        if ($row['price'] === null || (float) $row['price'] <= 0) {
            $this->addPriceListCreateRow($row, null, 'create_missing_skipped_empty_price', '', '', 'Wholesale price is empty.');

            return ['stat' => 'create_missing_skipped_empty_price'];
        }

        if (! $this->isAvailableStock($row['stock_status'])) {
            $this->addPriceListCreateRow($row, null, 'create_missing_skipped_out_of_stock', '', '', 'Wholesale price-list row is not available.');

            return ['stat' => 'create_missing_skipped_out_of_stock'];
        }

        $supplierArticle = $this->supplierArticleForPriceRow($row);
        if ($supplierArticle === '') {
            $this->addPriceListCreateRow($row, null, 'create_missing_skipped_duplicate_article', '', '', 'Cannot create supplier row without article.');

            return ['stat' => 'create_missing_skipped_duplicate_article'];
        }

        if (DB::table('supplier_products')->where('supplier_id', $supplierId)->where('supplier_article', $supplierArticle)->exists()) {
            $this->addPriceListCreateRow($row, null, 'create_missing_skipped_duplicate_article', '', '', 'BANIA supplier_product already exists for this article.');

            return ['stat' => 'create_missing_skipped_duplicate_article'];
        }

        $retailMatch = $this->matchRetailForPriceRow($row, $retailIndexes);
        if (! $retailMatch || empty($retailMatch['price'])) {
            $this->addPriceListCreateRow($row, null, 'create_missing_skipped_no_retail', '', '', 'Retail price was not found by article.');

            return ['stat' => 'create_missing_skipped_no_retail'];
        }

        $categoryId = $this->resolveCategoryIdForPriceRow($row);
        $brandId = $this->resolveBrandIdForPriceRow($row, $now);
        $productName = trim((string) $row['name']);
        $productSku = $this->nextKotlovSku();

        if ($dryRun) {
            $this->addPriceListCreateRow($row, $retailMatch, 'create_missing_candidate', '', $productSku, 'Would create product from BANIA wholesale price-list row.');

            return ['stat' => 'create_missing_candidate'];
        }

        $productId = (int) DB::table('products')->insertGetId([
            'category_id' => $categoryId,
            'brand_id' => $brandId,
            'supplier_id' => null,
            'name' => $productName,
            'slug' => $this->uniqueSlug($productName),
            'h1' => $productName,
            'sku' => $productSku,
            'price' => (float) $retailMatch['price'],
            'price_old' => null,
            'currency' => 'BYN',
            'content' => $this->priceListDescription($productName),
            'short_description' => $this->priceListShortDescription($productName),
            'images' => json_encode([], JSON_UNESCAPED_UNICODE),
            'specs' => json_encode([
                'Артикул поставщика' => $supplierArticle,
                'Поставщик' => 'BANIA.by',
            ], JSON_UNESCAPED_UNICODE),
            'unit' => 'шт',
            'warranty' => null,
            'is_active' => true,
            'is_archived' => false,
            'in_stock' => true,
            'availability_status' => Product::AVAILABILITY_IN_STOCK,
            'stock_qty' => 1,
            'is_featured' => false,
            'is_new' => true,
            'is_sale' => false,
            'sort_order' => 0,
            'meta_title' => $productName.' купить в %city%',
            'meta_keywords' => $productName.', BANIA.by',
            'meta_description' => Str::limit(strip_tags($this->priceListShortDescription($productName)), 250, ''),
            'rating' => 0,
            'reviews_count' => 0,
            'views_count' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $raw = [
            'source' => 'bania_google_wholesale_price_list',
            'needs_enrichment' => true,
            'google_price_list' => [
                'row' => $row['row'],
                'name' => $row['name'],
                'article' => $row['article'],
                'price_column' => 'OPT with VAT',
                'price_is_supplier_cost' => true,
                'stock_text' => $row['stock_text'],
            ],
            'google_retail_price_list' => [
                'row' => $retailMatch['row'] ?? null,
                'name' => $retailMatch['name'] ?? null,
                'article' => $retailMatch['article'] ?? null,
                'price' => $retailMatch['price'] ?? null,
            ],
        ];

        $supplierProductId = (int) DB::table('supplier_products')->insertGetId([
            'supplier_id' => $supplierId,
            'supplier_sync_id' => null,
            'product_id' => $productId,
            'product_sku' => $productSku,
            'supplier_article' => $supplierArticle,
            'supplier_article_normalized' => $this->normalizeArticle($supplierArticle),
            'supplier_name' => $productName,
            'source_url' => null,
            'source_wp_id' => null,
            'price' => (float) $row['price'],
            'currency' => 'BYN',
            'currency_rate' => 1,
            'price_byn' => (float) $row['price'],
            'in_stock' => true,
            'stock_quantity' => 1,
            'stock_status' => $row['stock_status'],
            'stock_text' => $row['stock_text'] !== '' ? $row['stock_text'] : null,
            'match_status' => 'created_from_price_list',
            'match_confidence' => '100',
            'raw' => json_encode($raw, JSON_UNESCAPED_UNICODE),
            'last_stock_synced_at' => $now,
            'last_synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->addPriceListCreateRow($row, $retailMatch, 'created_from_price_list', (string) $productId, $productSku, 'Created from BANIA wholesale price-list row.');

        return [
            'stat' => 'created_from_price_list',
            'product_id' => $productId,
            'supplier_product_id' => $supplierProductId,
        ];
    }

    private function supplierArticleForPriceRow(array $row): string
    {
        $article = trim((string) ($row['article'] ?? ''));
        if ($this->normalizeArticle($article) !== '') {
            return $article;
        }

        $rowNumber = (int) ($row['row'] ?? 0);

        return $rowNumber > 0 ? 'BANIA-PRICE-ROW-'.$rowNumber : '';
    }

    private function resolveBrandIdForPriceRow(array $row, $now): int
    {
        $name = (string) ($row['name'] ?? '');
        $brandMap = [
            'doorwood' => ['DoorWood', 'doorwood'],
            'aston' => ['ASTON', 'aston'],
            'harvia' => ['Harvia', 'harvia'],
            'tmf' => ['TMF', 'tmf'],
            'термофор' => ['TMF', 'tmf'],
            'везувий' => ['Везувий', 'vezuvij'],
            'былина' => ['Теплодар', 'teplodar'],
            'сибирский утес' => ['Теплодар', 'teplodar'],
            'сибирский утёс' => ['Теплодар', 'teplodar'],
            'сибирь' => ['НМК', 'nmk'],
            'теплодар' => ['Теплодар', 'teplodar'],
            'эверест' => ['Эверест', 'everest'],
            'everest' => ['Эверест', 'everest'],
            'этна' => ['ЭТНА', 'etna'],
            'факел' => ['Факел', 'fakel'],
        ];

        $normalized = $this->normalizeName($name);
        foreach ($brandMap as $needle => [$brandName, $slug]) {
            if (str_contains($normalized, $this->normalizeName($needle))) {
                return $this->ensureBrand($brandName, $slug, $now);
            }
        }

        return $this->ensureBrand('Банька', 'bania', $now);
    }

    private function ensureBrand(string $name, string $slug, $now): int
    {
        $brand = DB::table('brands')->where('slug', $slug)->orWhere('name', $name)->first(['id']);
        if ($brand) {
            return (int) $brand->id;
        }

        return (int) DB::table('brands')->insertGetId([
            'name' => $name,
            'slug' => $slug,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function resolveCategoryIdForPriceRow(array $row): int
    {
        $name = $this->normalizeName((string) ($row['name'] ?? ''));
        $slug = match (true) {
            str_contains($name, 'электро') || str_contains($name, 'harvia') => 'elektrokamenki',
            str_contains($name, 'дверц') || str_contains($name, 'дверк') || (str_contains($name, 'двер') && str_contains($name, 'печ')) => 'pechnoe-i-kaminnoe-lite',
            (str_contains($name, 'двер') && ! str_contains($name, 'печ')) => 'dveri-dlya-ban-i-saun',
            str_contains($name, 'топк') => 'topki',
            str_contains($name, 'котел') || str_contains($name, 'котёл') || str_contains($name, 'купер') => 'kotly',
            str_contains($name, 'печь камин') || str_contains($name, 'печь-камин') => 'pechi-kaminy',
            str_contains($name, 'мангал') || str_contains($name, 'казан') || str_contains($name, 'грил') || str_contains($name, 'шашлык') => 'mangaly',
            str_contains($name, 'шапк') || str_contains($name, 'мочал') || str_contains($name, 'коврик') || str_contains($name, 'ведро') || str_contains($name, 'обруч') || str_contains($name, 'средство') => 'aksessuary-dlya-bani',
            str_contains($name, 'камень') || str_contains($name, 'жадеит') || str_contains($name, 'нефрит') || str_contains($name, 'талько') => 'aksessuary-dlya-bani',
            str_contains($name, 'печь') || str_contains($name, 'пб ') => 'drovyanye-pechi-dlya-bani',
            default => 'aksessuary-dlya-bani',
        };

        $id = DB::table('categories')->where('slug', $slug)->value('id');
        if ($id) {
            return (int) $id;
        }

        return (int) DB::table('categories')->where('slug', 'aksessuary-dlya-bani')->value('id');
    }

    private function priceListShortDescription(string $productName): string
    {
        return 'Товар доступен к заказу. Актуальная цена и наличие указаны на странице.';
    }

    private function priceListDescription(string $productName): string
    {
        return '<p>'.e($productName).' доступен к заказу. Актуальная цена и наличие указаны на странице; дополнительные параметры можно уточнить у менеджера.</p>';
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'bania-product';
        $slug = $base;
        $i = 2;
        while (DB::table('products')->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }

    private function nextKotlovSku(): string
    {
        $max = DB::table('products')
            ->where('sku', 'like', 'KOTLOV-%')
            ->pluck('sku')
            ->map(fn ($sku) => preg_match('/^KOTLOV-(\d+)$/', (string) $sku, $match) ? (int) $match[1] : 0)
            ->max() ?? 0;

        $next = $max + 1;
        do {
            $sku = sprintf('KOTLOV-%06d', $next++);
        } while (DB::table('products')->where('sku', $sku)->exists());

        return $sku;
    }

    private function stockStatus(string $text): string
    {
        $normalized = $this->normalizeText($text);
        if ($normalized === '') {
            return 'out_of_stock';
        }

        if (str_contains($normalized, 'нет') || str_contains($normalized, 'отсутств') || str_contains($normalized, 'снят')) {
            return 'out_of_stock';
        }

        if (str_contains($normalized, 'заказ')) {
            return 'preorder';
        }

        if (str_contains($normalized, 'мало') || str_contains($normalized, 'заканч')) {
            return 'low_stock';
        }

        return str_contains($normalized, 'в наличии') ? 'in_stock' : 'unknown';
    }

    private function isAvailableStock(string $status): bool
    {
        return in_array($status, ['in_stock', 'low_stock'], true);
    }

    private function parseMoney(string $value): ?float
    {
        if (preg_match('/[A-Za-zА-Яа-яЁё]/u', $value)) {
            return null;
        }

        $normalized = trim(str_replace(["\xc2\xa0", ' '], '', $value));
        $normalized = preg_replace('/[^0-9,.\-]/u', '', $normalized) ?? '';
        if ($normalized === '' || $normalized === '-') {
            return null;
        }

        if (str_contains($normalized, ',') && str_contains($normalized, '.')) {
            $normalized = str_replace(',', '', $normalized);
        } else {
            $normalized = str_replace(',', '.', $normalized);
        }

        return is_numeric($normalized) ? round((float) $normalized, 2) : null;
    }

    private function cell(array $row, int $index): string
    {
        return trim((string) ($row[$index] ?? ''));
    }

    private function firstTextCell(array $cells): string
    {
        foreach ($cells as $cell) {
            $value = trim((string) $cell);
            if ($value !== '' && preg_match('/[A-Za-zА-Яа-яЁё]/u', $value)) {
                return $value;
            }
        }

        return '';
    }

    private function firstArticleCell(array $cells): string
    {
        foreach ($cells as $cell) {
            $value = trim((string) $cell);
            $article = $this->normalizeArticle($value);
            if ($article !== '' && preg_match('/[0-9]/', $article) && mb_strlen($article) >= 4) {
                return $value;
            }
        }

        return '';
    }

    private function lastMoneyCell(array $cells): ?float
    {
        $price = null;
        foreach ($cells as $cell) {
            if (preg_match('/[A-Za-zА-Яа-яЁё]/u', (string) $cell)) {
                continue;
            }

            $value = $this->parseMoney((string) $cell);
            if ($value !== null && $value > 0) {
                $price = $value;
            }
        }

        return $price;
    }

    private function normalizeArticle(string $value): string
    {
        $normalized = mb_strtoupper(preg_replace('/[^0-9A-ZА-ЯЁ]+/u', '', trim($value)) ?? '');

        return in_array($normalized, ['NULL', 'NA', 'VALUE', 'REF', 'DIV0'], true) ? '' : $normalized;
    }

    private function normalizeName(string $value): string
    {
        $original = $value;
        if (array_key_exists($original, $this->normalizedNames)) {
            return $this->normalizedNames[$original];
        }
        $value = $this->normalizeText($value);
        $value = preg_replace('/\b(печь|для|бани|банная|электрокаменка|каменка|электрическая|дровяная|пб)\b/u', ' ', $value) ?? $value;
        $value = preg_replace('/[^0-9a-zа-яё]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return $this->normalizedNames[$original] = trim($value);
    }

    private function isProductionBrand(string $brand): bool
    {
        $normalized = $this->normalizeBrand($brand);
        foreach (self::PRODUCTION_BRANDS as $allowedBrand) {
            if ($normalized === $this->normalizeBrand($allowedBrand)) {
                return true;
            }
        }

        return false;
    }

    private function isAllowedSupplierProduct(object $supplierProduct): bool
    {
        if ($this->isProductionBrand((string) ($supplierProduct->brand_name ?? ''))) {
            return true;
        }

        return in_array((string) ($supplierProduct->category_slug ?? ''), self::ALLOWED_CATEGORY_SLUGS, true)
            || in_array((string) ($supplierProduct->category_name ?? ''), self::ALLOWED_CATEGORY_NAMES, true);
    }

    private function normalizeBrand(string $brand): string
    {
        return $this->normalizeName($brand);
    }

    private function normalizeText(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = str_replace('ё', 'е', $value);
        $value = str_replace(["\xc2\xa0", '–', '—', '‑'], [' ', '-', '-', '-'], $value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    private function similarity(string $left, string $right): int
    {
        if ($left === '' || $right === '') {
            return 0;
        }

        if ($left === $right) {
            return 100;
        }

        if (str_contains($left, $right) || str_contains($right, $left)) {
            return 92;
        }

        similar_text($left, $right, $percent);

        return (int) round($percent);
    }

    private function addPriceListCreateRow(array $row, ?array $retailMatch, string $action, string $productId, string $productSku, string $note): void
    {
        $this->reportRows[] = [
            'price_row' => $row['row'] ?? '',
            'price_title' => $row['name'] ?? '',
            'price_article' => $row['article'] ?? '',
            'supplier_product_id' => '',
            'product_id' => $productId,
            'product_sku' => $productSku,
            'brand' => '',
            'supplier_title' => $row['name'] ?? '',
            'source_url' => '',
            'old_supplier_price' => '',
            'new_supplier_cost' => isset($row['price']) && $row['price'] !== null ? $this->formatDecimal((float) $row['price']) : '',
            'product_retail_price' => '',
            'suggested_retail_price' => isset($retailMatch['price']) ? $this->formatDecimal((float) $retailMatch['price']) : '',
            'suggested_retail_row' => $retailMatch['row'] ?? '',
            'suggested_retail_title' => $retailMatch['name'] ?? '',
            'suggested_retail_article' => $retailMatch['article'] ?? '',
            'suggested_retail_confidence' => $retailMatch['confidence'] ?? '',
            'retail_price_action' => $retailMatch ? 'retail_price_used_for_new_product' : 'retail_price_missing',
            'old_stock_status' => '',
            'new_stock_status' => $row['stock_status'] ?? '',
            'product_in_stock_before' => '',
            'match_type' => 'price_list_only',
            'confidence' => $retailMatch ? '100' : '',
            'action' => $action,
            'note' => $note,
        ];
    }

    private function addReportRow(array $row, array $match, string $action): void
    {
        $supplierProduct = $match['supplier_product'] ?? null;
        $retailMatch = $match['retail_match'] ?? null;
        $this->reportRows[] = [
            'price_row' => $row['row'] ?? '',
            'price_title' => $row['name'] ?? '',
            'price_article' => $row['article'] ?? '',
            'supplier_product_id' => $supplierProduct->id ?? '',
            'product_id' => $supplierProduct->product_id ?? '',
            'product_sku' => $this->supplierProductSku($supplierProduct),
            'brand' => $supplierProduct->brand_name ?? '',
            'supplier_title' => $supplierProduct->supplier_name ?? '',
            'source_url' => $supplierProduct->source_url ?? '',
            'old_supplier_price' => isset($supplierProduct->price_byn) ? $this->formatDecimal((float) $supplierProduct->price_byn) : '',
            'new_supplier_cost' => isset($row['price']) && $row['price'] !== null ? $this->formatDecimal((float) $row['price']) : '',
            'product_retail_price' => isset($supplierProduct->product_price) ? $this->formatDecimal((float) $supplierProduct->product_price) : '',
            'suggested_retail_price' => isset($retailMatch['price']) ? $this->formatDecimal((float) $retailMatch['price']) : '',
            'suggested_retail_row' => $retailMatch['row'] ?? '',
            'suggested_retail_title' => $retailMatch['name'] ?? '',
            'suggested_retail_article' => $retailMatch['article'] ?? '',
            'suggested_retail_confidence' => $retailMatch['confidence'] ?? '',
            'retail_price_action' => $this->retailPriceAction($supplierProduct, $retailMatch),
            'old_stock_status' => $supplierProduct->stock_status ?? '',
            'new_stock_status' => $row['stock_status'] ?? '',
            'product_in_stock_before' => isset($supplierProduct->product_in_stock) ? (int) $supplierProduct->product_in_stock : '',
            'match_type' => $match['match_type'] ?? '',
            'confidence' => $match['confidence'] ?? '',
            'action' => $action,
            'note' => $match['reason'] ?? '',
        ];
    }

    private function addReportRowFromSupplierProduct(object $supplierProduct, string $action): void
    {
        $this->reportRows[] = [
            'price_row' => '',
            'price_title' => '',
            'price_article' => '',
            'supplier_product_id' => $supplierProduct->id,
            'product_id' => $supplierProduct->product_id,
            'product_sku' => $this->supplierProductSku($supplierProduct),
            'brand' => $supplierProduct->brand_name,
            'supplier_title' => $supplierProduct->supplier_name,
            'source_url' => $supplierProduct->source_url,
            'old_supplier_price' => isset($supplierProduct->price_byn) ? $this->formatDecimal((float) $supplierProduct->price_byn) : '',
            'new_supplier_cost' => '',
            'product_retail_price' => isset($supplierProduct->product_price) ? $this->formatDecimal((float) $supplierProduct->product_price) : '',
            'suggested_retail_price' => '',
            'suggested_retail_row' => '',
            'suggested_retail_title' => '',
            'suggested_retail_article' => '',
            'suggested_retail_confidence' => '',
            'retail_price_action' => 'retail_price_missing',
            'old_stock_status' => $supplierProduct->stock_status,
            'new_stock_status' => 'out_of_stock',
            'product_in_stock_before' => (int) $supplierProduct->product_in_stock,
            'match_type' => 'missing_from_price_list',
            'confidence' => '',
            'action' => $action,
            'note' => 'No matching row in dynamic BANIA price list',
        ];
    }

    private function addManualRow(array $row, array $match): void
    {
        $supplierProduct = $match['supplier_product'] ?? null;
        $retailMatch = $match['retail_match'] ?? null;
        $this->manualRows[] = [
            'price_row' => $row['row'] ?? '',
            'price_title' => $row['name'] ?? '',
            'price_article' => $row['article'] ?? '',
            'possible_supplier_product_id' => $supplierProduct->id ?? '',
            'possible_product_id' => $supplierProduct->product_id ?? '',
            'possible_product_sku' => $this->supplierProductSku($supplierProduct),
            'possible_supplier_title' => $supplierProduct->supplier_name ?? '',
            'possible_product_title' => $supplierProduct->product_name ?? '',
            'old_supplier_price' => isset($supplierProduct->price_byn) ? $this->formatDecimal((float) $supplierProduct->price_byn) : '',
            'new_supplier_cost' => isset($row['price']) && $row['price'] !== null ? $this->formatDecimal((float) $row['price']) : '',
            'product_retail_price' => isset($supplierProduct->product_price) ? $this->formatDecimal((float) $supplierProduct->product_price) : '',
            'suggested_retail_price' => isset($retailMatch['price']) ? $this->formatDecimal((float) $retailMatch['price']) : '',
            'suggested_retail_row' => $retailMatch['row'] ?? '',
            'suggested_retail_title' => $retailMatch['name'] ?? '',
            'suggested_retail_article' => $retailMatch['article'] ?? '',
            'suggested_retail_confidence' => $retailMatch['confidence'] ?? '',
            'retail_price_action' => $this->retailPriceAction($supplierProduct, $retailMatch),
            'match_type' => $match['match_type'] ?? '',
            'confidence' => $match['confidence'] ?? '',
            'reason' => $match['reason'] ?? '',
        ];
    }

    private function supplierProductSku(?object $supplierProduct): string
    {
        if (! $supplierProduct) {
            return '';
        }

        return (string) (
            $supplierProduct->catalog_product_sku
            ?? $supplierProduct->product_sku
            ?? ''
        );
    }

    private function writeReports(): void
    {
        $dir = storage_path('app/reports/bania');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $stamp = now()->format('Ymd-His');
        if ($this->reportRows !== []) {
            $path = $dir.'/price-list-sync-'.$stamp.'.csv';
            $this->writeCsv($path, $this->reportRows);
            $this->info('Price-list report written: '.$path);
        }

        if ($this->manualRows !== []) {
            $path = $dir.'/price-list-manual-review-'.$stamp.'.csv';
            $this->writeCsv($path, $this->manualRows);
            $this->warn('Manual review written: '.$path);
        }
    }

    private function writeCsv(string $path, array $rows): void
    {
        $handle = fopen($path, 'w');
        fputcsv($handle, array_keys($rows[0]));
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        fclose($handle);
    }

    private function formatDecimal(float $value): string
    {
        return number_format($value, 2, '.', '');
    }

    private function loadAppliedManualLinkIndex(): array
    {
        $index = [];

        $rows = SupplierReviewDecision::query()
            ->where('supplier_code', self::SUPPLIER_CODE)
            ->where('decision', SupplierReviewDecision::DECISION_LINK)
            ->where('status', SupplierReviewDecision::STATUS_APPLIED)
            ->get(['supplier_product_id', 'product_id', 'supplier_article']);

        foreach ($rows as $row) {
            $supplierProductId = (int) ($row->supplier_product_id ?? 0);
            $productId = (int) ($row->product_id ?? 0);
            $article = $this->normalizeArticle((string) ($row->supplier_article ?? ''));

            if ($supplierProductId <= 0 || $productId <= 0 || $article === '') {
                continue;
            }

            $index[$supplierProductId.'|'.$productId.'|'.$article] = true;
        }

        return $index;
    }

    private function wasManualLinkApproved(array $row, array $match): bool
    {
        $supplierProduct = $match['supplier_product'] ?? null;
        if (! $supplierProduct) {
            return false;
        }

        $supplierProductId = (int) ($supplierProduct->id ?? 0);
        $productId = (int) ($supplierProduct->product_id ?? 0);
        $article = $this->normalizeArticle((string) ($row['article'] ?? ''));

        if ($supplierProductId <= 0 || $productId <= 0 || $article === '') {
            return false;
        }

        return isset($this->appliedManualLinkIndex[$supplierProductId.'|'.$productId.'|'.$article]);
    }
}
