<?php

namespace Tests\Feature;

use App\Services\PriceList\SupplierPriceDiff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SupplierPriceDiffTest extends TestCase
{
    use RefreshDatabase;

    private int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Bus::fake();
        $this->supplier = $this->insert('suppliers', ['name' => 'Fixture', 'code' => 'diff-fixture', 'currency' => 'BYN', 'currency_rate' => 1, 'is_active' => true]);
    }

    private function insert(string $table, array $values, string $at = '2026-12-01 10:00:00'): int
    {
        return DB::table($table)->insertGetId($values + ['created_at' => $at, 'updated_at' => $at]);
    }

    private function product(float $retail): int
    {
        $category = $this->insert('categories', ['name' => 'Fixture', 'slug' => 'diff-'.DB::table('categories')->count()]);

        return $this->insert('products', ['category_id' => $category, 'name' => 'Fixture', 'slug' => 'diff-product-'.DB::table('products')->count(), 'price' => $retail]);
    }

    private function offer(string $article, ?int $product, float $price, bool $inStock, string $at = '2026-12-01 10:00:00', string $currency = 'BYN', array $extra = []): void
    {
        $this->insert('supplier_products', ['supplier_id' => $this->supplier, 'supplier_article' => $article, 'supplier_name' => 'Fixture '.$article,
            'product_id' => $product, 'price' => $price, 'currency' => $currency, 'currency_rate' => 1, 'price_byn' => $price, 'in_stock' => $inStock,
            'match_status' => $product ? 'matched' : 'unmatched'] + $extra, $at);
    }

    /** @param  list<array>  $items */
    private function version(array $items, string $status = 'pending', ?int $declared = null, string $at = '2026-12-08 10:00:00'): int
    {
        $import = $this->insert('supplier_price_imports', ['supplier_id' => $this->supplier, 'filename' => 'fixture.xlsx', 'status' => $status,
            'total_rows' => $declared ?? count($items), 'imported_at' => $at], $at);
        foreach ($items as $item) {
            $currency = $item['currency'] ?? 'BYN';
            $this->insert('supplier_price_items', $item + ['supplier_id' => $this->supplier, 'import_id' => $import, 'name' => 'PRICE ROW '.$item['article'],
                'currency' => $currency, 'currency_rate' => 1, 'price_byn' => $currency === 'BYN' ? $item['price'] : null, 'in_stock' => true,
                'match_status' => isset($item['product_id']) ? 'matched' : 'unmatched', 'match_method' => isset($item['product_id']) ? 'sku' : null], $at);
        }

        return $import;
    }

    private function snapshot(): string
    {
        $all = [];
        foreach (Schema::getTableListing(null, false) as $table) {
            $records = DB::table($table)->get()->map(fn ($v) => json_encode($v))->all();
            sort($records);
            $all[$table] = $records;
        }

        return hash('sha256', json_encode($all));
    }

    private function diff(array $options = []): array
    {
        return app(SupplierPriceDiff::class)->run('diff-fixture', $options);
    }

    private function articles(array $result, string $category): array
    {
        return array_column($result['details'][$category]['rows'], 'article');
    }

    public function test_full_version_diff_is_complete_read_only_and_deterministic(): void
    {
        [$p1, $p2, $p3, $p4, $p5] = [$this->product(150), $this->product(200), $this->product(50), $this->product(80), $this->product(30)];
        $this->offer('A1', $p1, 100, true);
        $this->offer('A2', $p2, 200, true);
        $this->offer('A3', $p3, 50, true);
        $this->offer('A4', null, 10, false);
        $this->offer('A5', $p4, 80, true);
        $this->version([['article' => 'A1', 'price' => 100], ['article' => 'A2', 'price' => 200], ['article' => 'A5', 'price' => 80]], 'done', null, '2026-12-01 09:00:00');
        $import = $this->version([
            ['article' => 'A1', 'price' => 110, 'product_id' => $p1],
            ['article' => 'A2', 'price' => 400, 'product_id' => $p2],
            ['article' => 'A3', 'price' => 50, 'product_id' => $p3, 'in_stock' => false],
            ['article' => 'A4', 'price' => 10, 'in_stock' => false],
            ['article' => 'N1', 'price' => 30, 'product_id' => $p5, 'match_method' => 'name'],
        ]);

        $before = $this->snapshot();
        $queries = [];
        DB::listen(function ($e) use (&$queries) {
            $queries[] = $e->sql;
        });
        $a = $this->diff();
        $this->assertSame($a, $this->diff());
        $diffQueries = $queries;
        $this->assertSame($before, $this->snapshot());
        $this->assertNotEmpty($diffQueries);
        foreach ($diffQueries as $sql) {
            $this->assertMatchesRegularExpression('/^select\b/i', trim($sql));
            $this->assertDoesNotMatchRegularExpression('/select\s+\*/i', $sql);
        }

        $this->assertSame($import, $a['version']['import_id']);
        $this->assertSame(5, $a['version']['staged_rows']);
        $this->assertSame(['A1', 'A2'], $this->articles($a, 'price_changed'));
        $this->assertSame(['A2'], $this->articles($a, 'price_jump'));
        $this->assertSame(100.0, $a['details']['price_jump']['rows'][0]['delta']['percent']);
        $this->assertSame(10.0, $a['details']['price_changed']['rows'][0]['delta']['percent']);
        $this->assertSame(['A3'], $this->articles($a, 'stock_changed'));
        $this->assertSame(['A4'], $this->articles($a, 'unchanged'));
        $this->assertSame(['N1'], $this->articles($a, 'new'));
        $this->assertSame(['N1'], $this->articles($a, 'name_only_match'));
        $this->assertSame(['A4'], $this->articles($a, 'unmatched'));
        // Absent from the file is never zero stock.
        $this->assertSame(['A5'], $this->articles($a, 'absent_in_file'));
        $this->assertSame('absent_from_this_version_not_zero_stock', $a['details']['absent_in_file']['rows'][0]['meaning']);
        $this->assertTrue($a['details']['absent_in_file']['rows'][0]['current']['in_stock']);
        // Legacy prices:update would write the purchase price into retail.
        $this->assertSame(['A1', 'A2'], $this->articles($a, 'retail_would_change'));
        $this->assertSame(['retail_overwrite_risk', 'unmatched_rows', 'name_only_matches', 'price_jumps'], $a['flags']);
        $this->assertSame('review_required', $a['apply_readiness']);
        $this->assertSame([], $a['blocking_flags']);
        $this->assertContains('unit_of_measure', $a['not_recorded_in_staging']);
        $this->assertSame(64, strlen($a['version']['content_sha256']));

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
        Bus::assertNothingDispatched();
        Http::assertNothingSent();
    }

    public function test_quantity_is_compared_only_between_recorded_numbers(): void
    {
        $at = '2026-12-01 10:00:00';
        $this->offer('Q1', null, 100, true, $at, 'BYN', ['stock_quantity' => 20]);
        $this->offer('Q2', null, 100, true, $at, 'BYN', ['stock_quantity' => 20]);
        $this->offer('Q3', null, 100, true, $at, 'BYN', ['stock_quantity' => 20]);
        $this->offer('Q4', null, 100, true);
        $this->offer('Q5', null, 100, false, $at, 'BYN', ['stock_quantity' => 0, 'stock_status' => 'out_of_stock', 'stock_text' => 'Нет в файле поставщика']);
        $this->offer('Q6', null, 100, true, $at, 'BYN', ['stock_quantity' => 7]);
        $this->offer('Q7', null, 100, true);
        $this->offer('Q8', null, 100, true, $at, 'BYN', ['stock_quantity' => 5]);
        $this->offer('Q9', null, 100, false, $at, 'BYN', ['stock_quantity' => 0, 'stock_status' => 'out_of_stock']);
        $this->version([
            ['article' => 'Q1', 'price' => 100, 'stock_qty' => 1],
            ['article' => 'Q2', 'price' => 100, 'stock_qty' => 0, 'in_stock' => false],
            ['article' => 'Q3', 'price' => 100],
            ['article' => 'Q4', 'price' => 100, 'stock_qty' => 5],
            ['article' => 'Q5', 'price' => 100, 'stock_qty' => 3],
            ['article' => 'Q7', 'price' => 100],
            ['article' => 'Q8', 'price' => 100, 'stock_qty' => 5],
            ['article' => 'Q9', 'price' => 100, 'stock_qty' => 2],
            ['article' => 'N1', 'price' => 100, 'stock_qty' => 4],
        ]);

        $before = $this->snapshot();
        $queries = [];
        DB::listen(function ($e) use (&$queries) {
            $queries[] = $e->sql;
        });
        $r = $this->diff();
        $this->assertSame($r, $this->diff());
        $diffQueries = $queries;
        $this->assertSame($before, $this->snapshot());
        foreach ($diffQueries as $sql) {
            $this->assertMatchesRegularExpression('/^select\b/i', trim($sql));
        }
        $q = fn (string $category) => collect($r['details'][$category]['rows'])->keyBy('article')->map(fn ($row) => $row['quantity'])->all();

        // 20 → 1 with an unchanged in_stock flag is a change; explicit 20 → 0 too.
        $changed = $q('quantity_changed');
        $this->assertSame(['Q1', 'Q2', 'Q9'], array_keys($changed));
        $this->assertSame(['old' => 20, 'new' => 1, 'change' => -19, 'comparable' => true, 'old_state' => 'recorded', 'new_state' => 'recorded', 'unavailable_reason' => null], $changed['Q1']);
        $this->assertSame([20, 0, -20], [$changed['Q2']['old'], $changed['Q2']['new'], $changed['Q2']['change']]);
        // An explicit 0 stored by the supplier is a number, not an absence marker.
        $this->assertSame([0, 2, 2], [$changed['Q9']['old'], $changed['Q9']['new'], $changed['Q9']['change']]);
        $this->assertNotContains('Q1', $this->articles($r, 'stock_changed'));
        $this->assertNotContains('Q1', $this->articles($r, 'unchanged'));

        $unavailable = $q('quantity_not_comparable');
        $this->assertSame(['Q3', 'Q4', 'Q5'], array_keys($unavailable));
        // Not recorded in the version: no quantity is derived from in_stock=true, no zero is substituted.
        $this->assertSame([20, null, null, 'staged_quantity_not_recorded'], [$unavailable['Q3']['old'], $unavailable['Q3']['new'], $unavailable['Q3']['change'], $unavailable['Q3']['unavailable_reason']]);
        $this->assertSame([null, 5, 'current_quantity_not_recorded'], [$unavailable['Q4']['old'], $unavailable['Q4']['new'], $unavailable['Q4']['unavailable_reason']]);
        // A zero the sync wrote because the row left the feed is not the supplier's number.
        $this->assertSame([null, 3, 'derived_from_absence', 'current_zero_written_for_absence'], [$unavailable['Q5']['old'], $unavailable['Q5']['new'], $unavailable['Q5']['old_state'], $unavailable['Q5']['unavailable_reason']]);

        $absent = $q('absent_in_file');
        $this->assertSame(['Q6'], array_keys($absent));
        $this->assertSame([7, null, false, 'absent_from_file'], [$absent['Q6']['old'], $absent['Q6']['new'], $absent['Q6']['comparable'], $absent['Q6']['new_state']]);
        $this->assertSame([null, 4, 'no_current_offer'], [$q('new')['N1']['old'], $q('new')['N1']['new'], $q('new')['N1']['unavailable_reason']]);
        $this->assertSame(['Q7', 'Q8'], $this->articles($r, 'unchanged'));
        $this->assertSame(0, $q('unchanged')['Q8']['change']);
        $this->assertSame(7, $r['version']['rows_with_quantity']);
        foreach (['quantity_changes', 'quantity_not_comparable'] as $flag) {
            $this->assertContains($flag, $r['flags']);
            $this->assertNotContains($flag, $r['blocking_flags']);
        }

        $this->assertSame(0, Artisan::call('supplier:price-diff', ['supplier' => 'diff-fixture']));
        $table = Artisan::output();
        $this->assertStringContainsString('20 → 1 (−19)', $table);
        $this->assertStringContainsString('20 → 0 (−20)', $table);
        $this->assertStringContainsString('недоступно: 20 / не записано', $table);
        $this->assertStringContainsString('недоступно: ноль за отсутствие / 3', $table);
        $this->assertStringContainsString('недоступно: 7 / нет в файле', $table);
        $this->assertSame($before, $this->snapshot());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_duplicates_and_unknown_articles_do_not_inflate_coverage(): void
    {
        foreach (['A1', 'A2', 'A3', 'A4'] as $article) {
            $this->offer($article, null, 100, true);
        }
        $this->offer('G1', null, 100, false, '2026-12-01 10:00:00', 'BYN', ['stock_quantity' => 0, 'stock_text' => 'Нет в файле поставщика']);
        // 8 rows ≥ 5 offers, but only one known article: A1 five times and three articles the base does not know.
        $rows = array_merge(array_fill(0, 5, ['article' => 'A1', 'price' => 100]), [['article' => 'N1', 'price' => 1], ['article' => 'N2', 'price' => 1], ['article' => 'N3', 'price' => 1]]);
        $import = $this->version($rows);
        $before = $this->snapshot();
        $r = $this->diff(['import_id' => $import]);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(8, $r['version']['staged_rows']);
        $this->assertSame([
            'base_source' => 'current_offers', 'base_unique_articles' => 4, 'base_excluded_zeroed_for_absence' => 1,
            'version_unique_articles' => 4, 'covered_base_articles' => 1, 'version_articles_not_in_base' => 3,
            'percent' => 25.0, 'threshold_percent' => 50.0, 'below_threshold' => true, 'note' => 'threshold_is_a_signal_not_proof_of_completeness',
        ], $r['coverage']);
        $this->assertContains('partial_file', $r['blocking_flags']);

        // Covering every known article passes the threshold but is still only «review_required», never proof.
        $full = $this->version([['article' => 'A1', 'price' => 100], ['article' => 'A1', 'price' => 100], ['article' => 'A2', 'price' => 100],
            ['article' => 'A3', 'price' => 100], ['article' => 'A4', 'price' => 100]], 'pending', null, '2026-12-08 11:00:00');
        $r = $this->diff(['import_id' => $full, 'previous_id' => $import]);
        $this->assertSame([100.0, false], [$r['coverage']['percent'], $r['coverage']['below_threshold']]);
        $this->assertNotContains('partial_file', $r['flags']);
        $this->assertNotSame('ready', $r['apply_readiness']);

        $this->assertSame(0, Artisan::call('supplier:price-diff', ['supplier' => 'diff-fixture', '--import-id' => (string) $import]));
        $this->assertStringContainsString('1 из 4 уникальных артикулов = 25%', Artisan::output());
    }

    public function test_coverage_falls_back_to_previous_version_and_is_unavailable_without_a_base(): void
    {
        $first = $this->version([['article' => 'A1', 'price' => 100]]);
        $r = $this->diff(['import_id' => $first]);
        $this->assertNull($r['coverage']['percent']);
        $this->assertContains('coverage_unavailable', $r['flags']);
        $this->assertNotContains('partial_file', $r['flags']);
        $second = $this->version([['article' => 'A1', 'price' => 100], ['article' => 'A1', 'price' => 100], ['article' => 'B1', 'price' => 1]], 'pending', null, '2026-12-08 11:00:00');
        $this->assertSame(['previous_version', 100.0], [$this->diff(['import_id' => $second])['coverage']['base_source'], $this->diff(['import_id' => $second])['coverage']['percent']]);
    }

    public function test_empty_failed_and_unfinished_versions_are_blocked(): void
    {
        $this->offer('A1', null, 100, true);
        $empty = $this->version([]);
        $this->assertSame(['empty_version'], $this->diff(['import_id' => $empty])['blocking_flags']);
        $failed = $this->version([['article' => 'A1', 'price' => 100]], 'failed');
        $this->assertContains('import_failed', $this->diff(['import_id' => $failed])['blocking_flags']);
        $processing = $this->version([['article' => 'A1', 'price' => 100]], 'processing', 3);
        $r = $this->diff(['import_id' => $processing]);
        $this->assertContains('import_not_ready', $r['blocking_flags']);
        $this->assertContains('staging_incomplete', $r['blocking_flags']);
        $this->assertSame('blocked', $r['apply_readiness']);
    }

    public function test_partial_repeat_concurrent_and_stale_baseline(): void
    {
        foreach (['A1', 'A2', 'A3', 'A4'] as $article) {
            $this->offer($article, null, 100, true);
        }
        $first = $this->version([['article' => 'A1', 'price' => 100]], 'done');
        $second = $this->version([['article' => 'A1', 'price' => 100]], 'pending', null, '2026-12-08 11:00:00');
        $r = $this->diff(['import_id' => $second]);
        $this->assertSame($first, $r['baseline']['previous_import_id']);
        $this->assertContains('same_content_as_previous', $r['flags']);
        $this->assertContains('partial_file', $r['blocking_flags']);
        $this->assertSame(3, $r['counts']['absent_in_file']);

        $this->version([['article' => 'A1', 'price' => 100]], 'pending', null, '2026-12-08 12:00:00');
        $this->assertContains('concurrent_imports', $this->diff(['import_id' => $second])['blocking_flags']);

        DB::table('supplier_products')->where('supplier_article', 'A2')->update(['updated_at' => '2026-12-08 11:30:00']);
        $r = $this->diff(['import_id' => $second]);
        $this->assertContains('baseline_changed_after_staging', $r['blocking_flags']);
        $this->assertSame(1, $r['baseline']['offers_changed_after_staging']);
    }

    public function test_currency_price_duplicate_and_link_problems_block_apply(): void
    {
        $p1 = $this->product(100);
        $p2 = $this->product(100);
        $this->offer('E1', null, 100, true);
        $this->offer('L1', $p1, 100, true);
        $import = $this->version([
            ['article' => 'E1', 'price' => 30, 'currency' => 'EUR', 'currency_rate' => 3.5],
            ['article' => 'Z1', 'price' => 0],
            ['article' => 'D1', 'price' => 10],
            ['article' => 'D1', 'price' => 12],
            ['article' => 'L1', 'price' => 100, 'product_id' => $p2],
        ]);
        $r = $this->diff(['import_id' => $import]);
        $this->assertSame(['E1'], $this->articles($r, 'currency_mismatch'));
        $this->assertSame(['Z1'], $this->articles($r, 'non_positive_price'));
        $this->assertSame(['D1'], $this->articles($r, 'duplicate_article'));
        $this->assertTrue($r['details']['duplicate_article']['rows'][0]['conflicting_values']);
        $this->assertSame(['L1'], $this->articles($r, 'link_conflict'));
        $this->assertSame(['BYN' => 4, 'EUR' => 1], $r['version']['currencies']);
        foreach (['mixed_currency', 'mixed_rate'] as $flag) {
            $this->assertContains($flag, $r['flags']);
        }
        foreach (['mixed_currency', 'currency_mismatch', 'non_positive_prices', 'duplicate_article_conflicts', 'link_conflicts'] as $flag) {
            $this->assertContains($flag, $r['blocking_flags']);
        }
        $this->assertSame('blocked', $r['apply_readiness']);
    }

    public function test_detail_limit_and_cli(): void
    {
        foreach (range(1, 3) as $n) {
            $this->offer('A'.$n, null, 100, true);
        }
        $this->version([['article' => 'A1', 'price' => 101], ['article' => 'A2', 'price' => 102], ['article' => 'A3', 'price' => 103]]);
        $r = $this->diff(['limit' => 2]);
        $this->assertSame(3, $r['counts']['price_changed']);
        $this->assertTrue($r['details']['price_changed']['truncated']);
        $this->assertCount(2, $r['details']['price_changed']['rows']);

        $before = $this->snapshot();
        $this->assertSame(0, Artisan::call('supplier:price-diff', ['supplier' => 'diff-fixture', '--format' => 'json']));
        $this->assertTrue(json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)['read_only']);
        $this->assertSame(0, Artisan::call('supplier:price-diff', ['supplier' => 'diff-fixture']));
        $this->assertSame(2, Artisan::call('supplier:price-diff', ['supplier' => 'missing']));
        $this->assertSame(2, Artisan::call('supplier:price-diff', ['supplier' => 'diff-fixture', '--format' => 'raw']));
        $this->assertSame(2, Artisan::call('supplier:price-diff', ['supplier' => 'diff-fixture', '--import-id' => 'x']));
        $this->assertSame(2, Artisan::call('supplier:price-diff', ['supplier' => 'diff-fixture', '--limit' => '0']));
        $this->assertSame(2, Artisan::call('supplier:price-diff', ['supplier' => 'diff-fixture', '--previous-id' => '999']));
        $this->assertSame($before, $this->snapshot());
    }
}
