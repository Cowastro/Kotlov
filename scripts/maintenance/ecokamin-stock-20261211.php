<?php

namespace Kotlov\Maintenance\Eco20261211;

use App\Models\CrmMailMessage;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\ProductWarehouseStock;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\EcokaminWarehouseStockImporter;
use App\Services\Suppliers\EcokaminStockFile;
use App\Services\Suppliers\EcokaminStockVariantSplit;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$mode = getenv('ECOKAMIN_MAINTENANCE_MODE');
if (! in_array($mode, ['dry-run', 'apply'], true)) {
    throw new \RuntimeException('Explicit mode required');
}
$apply = $mode === 'apply';
$receipt = storage_path('app/private/maintenance/ecokamin-stock-20261211-repair-applied.json');
$backup = storage_path('app/private/maintenance/ecokamin-stock-20261211-repair-before.json');
if ($apply && (is_file($receipt) || is_file($backup))) {
    throw new \RuntimeException('Prior receipt/backup exists: inspect outcome; never repeat blindly');
}
$allowed = ['products', 'supplier_products', 'product_warehouse_stocks', 'integration_products'];
$writes = [];
DB::connection()->beforeExecuting(function ($sql, $bindings) use ($allowed, &$writes) {
    if (preg_match('/^\s*(insert\s+into|update|delete\s+from)\s+[`"]?(\w+)/i', $sql, $m)) {
        if (! in_array(strtolower($m[2]), $allowed, true) || str_starts_with(strtolower($m[1]), 'delete')) {
            throw new \RuntimeException('Write outside permitted catalog/stock tables');
        }
        if ($m[2] === 'product_warehouse_stocks' && preg_match('/reserved_quantity|total_quantity|shipping_quantity/i', $sql)) {
            throw new \RuntimeException('Forbidden H/I/J write');
        }
        $writes[] = $m[2];
    } elseif (! preg_match('/^\s*(select|show|pragma|set|savepoint|release|rollback)/i', $sql)) {
        throw new \RuntimeException('Unexpected SQL statement');
    }
});
DB::beginTransaction();
try {
    $supplier = Supplier::whereKey(34)->where('code', 'sanbusinessgroup')->where('is_active', true)->lockForUpdate()->firstOrFail();
    $message = CrmMailMessage::select('id', 'metadata')->findOrFail(2136);
    $file = $message->metadata['attachments'][0] ?? [];
    $path = Storage::disk('local')->path($file['path'] ?? '');
    $expected = '237f5e347c9bd348ef5685ec2cc0b016cdeb48e968b6645c28211ff41062b7e9';
    if (! is_file($path) || hash_file('sha256', $path) !== $expected) {
        throw new \RuntimeException('Original source hash mismatch');
    }
    $payload = app(EcokaminStockFile::class)->read($path, '2026-12-11', $file['name'], false, true);
    if (count($payload['items']) !== 224 || $payload['control_available'] !== 1494.0) {
        throw new \RuntimeException('Unexpected full snapshot');
    }
    $before = ProductWarehouseStock::where('supplier_id', 34)->where('warehouse_code', 'ecokamin-moscow')->lockForUpdate()->get();
    if (substr((string) $before->max('as_of_date'), 0, 10) > '2026-12-04') {
        throw new \RuntimeException('Warehouse changed after audited baseline');
    }
    $source = IntegrationSource::where('code', 'ecokamin_moscow')->where('supplier_id', 34)->where('is_active', true)->firstOrFail();
    $variants = [
        ['article' => 'PK174', 'parent_id' => 11425, 'parent_sku' => 'PS-011.425', 'sku' => 'ECOKAMIN-PK174'],
        ['article' => 'KP001', 'parent_id' => 12218, 'parent_sku' => 'PS-012.218', 'sku' => 'ECOKAMIN-KP001'],
        ['article' => 'PK 166', 'parent_id' => 8958, 'parent_sku' => 'PS-008.958', 'sku' => 'ECOKAMIN-PK166'],
        ['article' => 'TDN1000LB', 'parent_id' => 9169, 'parent_sku' => 'PS-009.169', 'sku' => 'ECOKAMIN-TDN1000LB'],
    ];
    $backupData = ['source_sha256' => $expected, 'captured_at' => gmdate('c'), 'warehouse_before' => $before->map->getRawOriginal()->all(),
        'links_before' => SupplierProduct::where('supplier_id', 34)->whereIn('supplier_article', array_column($variants, 'article'))->get()->map->getRawOriginal()->all(),
        'offers_before' => IntegrationProduct::where('integration_source_id', $source->id)->get(['id', 'product_id', 'stock_quantity', 'stock_confirmed_at', 'updated_at'])->map->getRawOriginal()->all()];
    if ($apply) {
        if (! is_dir(dirname($backup))) {
            mkdir(dirname($backup), 0700, true);
        }
        $h = fopen($backup, 'x');
        if (! $h) {
            throw new \RuntimeException('Cannot create exclusive private backup');
        }
        fwrite($h, json_encode($backupData, JSON_THROW_ON_ERROR));
        fclose($h);
        chmod($backup, 0600);
    }
    $split = app(EcokaminStockVariantSplit::class)->split($payload, $variants);
    $importer = app(EcokaminWarehouseStockImporter::class);
    $plan = $importer->plan($payload, false);
    if ($plan['duplicate_targets'] !== 0 || $plan['eligible'] < 130 || $plan['will_zero'] > 5) {
        throw new \RuntimeException('Unexpected plan: stop before stock application');
    }
    $unmatched = collect($plan['rows'])->whereNotNull('reason')->countBy('reason')->all();
    $result = ['mode' => $mode, 'source_sha256' => $expected, 'source_rows' => count($payload['items']), 'eligible' => $plan['eligible'],
        'skipped' => $plan['skipped'], 'skip_reasons' => $unmatched, 'duplicate_targets' => $plan['duplicate_targets'], 'positive_missing_would_zero' => $plan['will_zero'], 'split' => $split];
    if ($apply) {
        $applied = $importer->importPayload($payload, false);
        $result['import'] = array_intersect_key($applied, array_flip(['matched', 'unmatched', 'zeroed', 'partial']));
        $parentIds = array_column($variants, 'parent_id');
        $articles = ['PKN174', 'PK174', 'KPN202', 'KP001', 'PK166M', 'PK 166', 'TDNP1000LB', 'TDN1000LB'];
        $verified = ProductWarehouseStock::where('supplier_id', 34)->where('warehouse_code', 'ecokamin-moscow')->whereIn('external_article', $articles)->get(['product_id', 'external_article', 'available_quantity', 'as_of_date']);
        if ($verified->count() !== 8 || $verified->pluck('product_id')->unique()->count() !== 8) {
            throw new \RuntimeException('Eight exact variants not isolated');
        }
        $expectedQty = ['PKN174' => 0, 'PK174' => 0, 'KPN202' => 0, 'KP001' => 4, 'PK166M' => 2, 'PK 166' => 1, 'TDNP1000LB' => 2, 'TDN1000LB' => 0];
        foreach ($verified as $row) {
            if ((float) $row->available_quantity !== (float) $expectedQty[$row->external_article]) {
                throw new \RuntimeException('Variant quantity mismatch');
            }
        }
        foreach ($before as $old) {
            $after = ProductWarehouseStock::findOrFail($old->id);
            foreach (['reserved_quantity', 'total_quantity', 'shipping_quantity'] as $field) {
                if ($old->getRawOriginal($field) !== $after->getRawOriginal($field)) {
                    throw new \RuntimeException('H/I/J changed');
                }
            }
        }
        $result['verified_variants'] = $verified->toArray();
        $result['write_tables'] = array_values(array_unique($writes));
        $result['h_i_j_preserved'] = true;
        DB::commit();
        $result['committed_at_utc'] = gmdate('c');
        $h = fopen($receipt, 'x');
        if (! $h) {
            throw new \RuntimeException('Committed; receipt failed, inspect before retry');
        }fwrite($h, json_encode($result, JSON_THROW_ON_ERROR));
        fclose($h);
        chmod($receipt, 0600);
    } else {
        DB::rollBack();
        $result['persisted'] = false;
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
} catch (\Throwable $e) {
    if (DB::transactionLevel() > 0) {
        DB::rollBack();
    }throw $e;
}
