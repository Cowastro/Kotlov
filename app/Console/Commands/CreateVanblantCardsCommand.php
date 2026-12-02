<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Cards for the models Ванблант stocks or pechibani.by sells that we had no card for (database/data/*.json: name,
 * sku, category, price, specs, own text, photos of the manufacturer in public/img/products/…). A card is created
 * once (by sku) and its specs go to the filter attributes; prices and stock come with supplier:sync-vanblant,
 * which links the card by model on its next run.
 *
 *   php artisan supplier:vanblant-create database/data/plamen_vanblant_cards_2026.json            # dry run
 *   php artisan supplier:vanblant-create database/data/plamen_vanblant_cards_2026.json --apply
 */
class CreateVanblantCardsCommand extends Command
{
    protected $signature = 'supplier:vanblant-create {file : Data file} {--apply : Create the cards}';

    protected $description = 'Create Plamen cards missing for Ванблант offers from a data file';

    public function handle(): int
    {
        $data = json_decode((string) @file_get_contents(base_path((string) $this->argument('file'))), true);
        if (! is_array($data) || empty($data['products'])) {
            $this->error('Файл данных не прочитан.');

            return self::FAILURE;
        }
        $brand = Brand::query()->where('slug', $data['brand'])->first();
        $categories = Category::query()->whereIn('slug', array_unique(array_column($data['products'], 'category')))->pluck('id', 'slug');
        if (! $brand || $categories->count() !== count(array_unique(array_column($data['products'], 'category')))) {
            $this->error('Нет бренда или категории.');

            return self::FAILURE;
        }
        $stats = ['created' => 0, 'kept' => 0, 'missing_photos' => 0];
        $created = [];
        foreach ($data['products'] as $row) {
            if (Product::query()->where('sku', $row['sku'])->exists()) {
                $stats['kept']++;
                $this->line("audit.vanblant_create.kept={$row['sku']}");

                continue;
            }
            $images = array_values(array_filter($row['images'], fn (string $path) => is_file(public_path($path))));
            if (count($images) !== count($row['images'])) {
                $stats['missing_photos']++;
            }
            $stats['created']++;
            $this->line("audit.vanblant_create.created={$row['sku']}");
            if (! $this->option('apply')) {
                continue;
            }
            $product = Product::query()->create([
                'name' => $row['name'], 'h1' => $row['name'], 'slug' => $this->uniqueSlug($row['name']), 'sku' => $row['sku'],
                'category_id' => $categories[$row['category']], 'brand_id' => $brand->id,
                'short_description' => $row['short_description'], 'content' => $row['content'], 'specs' => $row['specs'],
                'images' => $images, 'content_source_url' => $row['source_url'] ?? null,
                'meta_title' => $row['meta_title'], 'meta_description' => $row['meta_description'],
                'price' => $row['price'], 'currency' => 'BYN', 'unit' => 'шт',
                'is_active' => $images !== [], 'is_archived' => false, 'is_new' => true,
                'created_via' => $images !== [] ? null : Product::CREATED_VIA_AWAITING_PHOTOS,
                'requires_price_confirmation' => false, 'availability_status' => Product::AVAILABILITY_CHECK,
            ]);
            $created[] = (int) $product->id;
        }
        if ($created !== []) {
            Artisan::call('products:sync-specs-attributes', ['--apply' => true, '--id' => $created]);
            Cache::forget('home:data');
        }
        $this->line('metric.status='.($this->option('apply') ? 'applied' : 'dry_run'));
        foreach ($stats as $key => $value) {
            $this->line("metric.vanblant_create.{$key}={$value}");
        }

        return self::SUCCESS;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name), 180, '');
        $slug = $base;
        for ($i = 2; Product::query()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }
}
