<?php

/** Read-only public catalogue export. Run from the application root; no credentials or prices. */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$categories = App\Models\Category::get(['id', 'parent_id', 'slug']);
$slugs = [...App\Support\Catalog\PumpCatalog::PICKER_CATEGORIES, 'vodosnabzhenie', 'promyshlennye-nasosy', 'kanalizatsionnye-nasosy-sukhoy-ustanovki'];
$ids = $categories->whereIn('slug', $slugs)->pluck('id')->all();
do {
    $previous = count($ids);
    $ids = array_values(array_unique([...$ids, ...$categories->whereIn('parent_id', $ids)->pluck('id')->all()]));
} while (count($ids) > $previous);
$rows = [];
$materials = app(App\Services\PumpCatalogMaterials::class);
App\Models\Product::active()->notArchived()->whereIn('category_id', $ids)->whereNotNull('drawings')
    ->with(['brand', 'category', 'allAttributeValues.attribute', 'allAttributeValues.option'])
    ->chunkById(200, function ($products) use (&$rows, $materials) {
        foreach ($products as $product) {
            $files = $materials->forProduct($product);
            $graphs = [];
            foreach ($files['drawings'] as $drawing) {
                if (! $drawing['is_graph']) {
                    continue;
                }
                $path = public_path(ltrim(parse_url($drawing['url'], PHP_URL_PATH), '/'));
                $graphs[] = ['url' => $drawing['url'], 'title' => $drawing['title'], 'sha256' => is_file($path) ? hash_file('sha256', $path) : null];
            }
            if ($graphs === []) {
                continue;
            }
            $facts = [];
            foreach ($product->allAttributeValues as $value) {
                $key = $value->attribute?->name ?? '';
                $text = $value->option?->name ?? $value->value;
                if (is_scalar($text) && preg_match('/частот|оборот|скорост|frequency|speed|rpm|номинальн.*мощност|электросет|напряж|питани|исполнени|диаметр.*колес|тип.*насос/iu', $key)) {
                    $facts[] = ['key' => $key, 'value' => (string) $text, 'unit' => $value->attribute?->suffix];
                }
            }
            foreach (is_array($product->specs) ? $product->specs : [] as $key => $value) {
                $name = is_array($value) ? ($value['key'] ?? '') : $key;
                $text = is_array($value) ? ($value['value'] ?? '') : $value;
                if (is_string($name) && is_scalar($text) && preg_match('/частот|оборот|скорост|frequency|speed|rpm|номинальн.*мощност|электросет|напряж|питани|исполнени|диаметр.*колес|тип.*насос/iu', $name)) {
                    $facts[] = ['key' => $name, 'value' => (string) $text, 'unit' => is_array($value) ? ($value['unit'] ?? '') : ''];
                }
            }
            $rows[] = ['product_id' => $product->id, 'sku' => $product->sku, 'name' => $product->name, 'brand' => $product->brand?->name,
                'identity_hash' => App\Models\PumpPerformanceCurve::identity($product), 'category' => $product->category->slug,
                'product_url' => '/'.$product->category->slug.'/'.$product->slug, 'graphs' => $graphs, 'facts' => $facts, 'documents' => $files['documents']];
        }
    });
$path = storage_path('app/reports/pumps/public-graph-catalog.json');
Illuminate\Support\Facades\File::ensureDirectoryExists(dirname($path));
file_put_contents($path, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo 'pump_graph_products='.count($rows).PHP_EOL;
echo 'pump_graph_images='.array_sum(array_map(fn ($row) => count($row['graphs']), $rows)).PHP_EOL;
