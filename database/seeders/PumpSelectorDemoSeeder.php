<?php

namespace Database\Seeders;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\PumpPerformanceCurve;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Local synthetic demonstration only; never run against the shop database. */
class PumpSelectorDemoSeeder extends Seeder
{
    public function run(): void
    {
        $database = (string) config('database.connections.sqlite.database');
        $testingDatabase = app()->environment('testing') && (
            (DB::getDriverName() === 'sqlite' && $database === ':memory:')
            || (DB::getDriverName() === 'mysql' && str_ends_with(DB::connection()->getDatabaseName(), '_test'))
        );
        $localDemo = app()->environment('local') && DB::getDriverName() === 'sqlite'
            && realpath($database) !== false && realpath($database) === realpath(storage_path('app/pump-selector-demo.sqlite'));
        if (! $testingDatabase && ! $localDemo) {
            throw new \RuntimeException('Demo seeder requires the isolated local pump-selector-demo.sqlite database.');
        }
        $brand = Brand::firstOrCreate(['slug' => 'pump-selector-demo'], ['name' => 'DEMO']);
        foreach (['multistage' => 'mnogostupenchatye-nasosy', 'monoblock' => 'konsolnye-i-monoblochnye-nasosy'] as $type => $slug) {
            $category = Category::firstOrCreate(['slug' => $slug], ['name' => $type === 'multistage' ? 'Многоступенчатые насосы' : 'Моноблочные насосы', 'is_active' => true]);
            foreach ([['63', 63, 50], ['76', 76, 50], ['LOW', 55, 50], ['RANGE', 70, 50], ['60HZ', 70, 60], ['UNKNOWN', null, 50]] as $i => [$variant, $head, $hz]) {
                $product = Product::firstOrCreate(['sku' => 'DEMO-'.$type.'-'.$variant], ['category_id' => $category->id, 'brand_id' => $brand->id, 'name' => 'DEMO · '.($type === 'multistage' ? 'Многоступенчатый' : 'Моноблочный').' '.$variant, 'slug' => 'demo-'.$type.'-'.strtolower($variant), 'price' => 1000 + $i * 200, 'is_active' => true, 'is_archived' => false, 'specs' => [['key' => 'Максимальный расход', 'value' => '35', 'unit' => 'м³/ч'], ['key' => 'Максимальный напор', 'value' => '100', 'unit' => 'м']]]);
                if ($head === null) {
                    continue;
                }
                PumpPerformanceCurve::updateOrCreate(['product_id' => $product->id, 'version' => 'DEMO-'.$variant], [
                    'identity_hash' => PumpPerformanceCurve::identity($product), 'brand' => $brand->name, 'article' => $product->sku, 'frequency_hz' => $hz, 'speed_rpm' => $hz === 50 ? 2900 : 3500,
                    'points' => $variant === 'RANGE' ? [[0, 100], [10, 80], [15, 70]] : [[0, 100], [10, $head + 12], [18, $head], [30, 30]],
                    'source_url' => 'fixture://pump-selector-v1', 'source_revision' => 'synthetic-v1', 'source_page' => 'Acceptance fixture '.$variant,
                    'source_kind' => 'synthetic', 'verified_at' => now(), 'documents' => [],
                    'installation' => ['voltage' => '380', 'power_kw' => 5.5, 'orientation' => 'horizontal', 'inlet' => 'DN50', 'outlet' => 'DN32', 'connection' => 'flanged'],
                ]);
            }
        }
    }
}
