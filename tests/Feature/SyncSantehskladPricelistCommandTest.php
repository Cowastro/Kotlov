<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SyncSantehskladPricelistCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_copy_is_cleaned_without_changing_price_or_technical_details(): void
    {
        $category = Category::create(['name' => 'Вентиляторы', 'slug' => 'fan-description-test']);
        $product = Product::create([
            'category_id' => $category->id,
            'name' => 'Вентилятор наддува СРS-25',
            'slug' => 'srs-25-description-test',
            'price' => 150,
            'content' => '<p>Производительность 200 м³/ч.</p><ul><li>Исполнение по прайсу производителя: с фланцем.</li></ul>'
                .'<p>Цена сформирована по прайсу официального поставщика от 17.09.2026. Наличие подтвердит менеджер.</p>',
            'meta_description' => 'Вентилятор наддува для твердотопливного котла. Цена поставщика, подбор и заказ с подтверждением наличия в KOTLOV.BY.',
        ]);

        $migration = require database_path('migrations/2026_12_03_570000_clean_supplier_pricelist_product_copy.php');
        $migration->up();
        $migration->up();
        $product->refresh();

        $this->assertSame(
            '<p>Производительность 200 м³/ч.</p><ul><li>Исполнение: с фланцем.</li></ul><p>Наличие подтвердит менеджер.</p>',
            $product->content,
        );
        $this->assertSame('Вентилятор наддува для твердотопливного котла.', $product->meta_description);
        $this->assertSame('150.00', $product->price);
    }

    public function test_boiler_only_row_is_relinked_away_from_a_kipi_bundle_and_does_not_change_bundle_price(): void
    {
        $brand = Brand::create(['name' => 'Sakovich', 'slug' => 'sakovich-bundle-guard', 'is_active' => true]);
        $category = Category::create(['name' => 'Котлы', 'slug' => 'sakovich-bundle-guard']);
        $bareBoiler = Product::create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'Пеллетный котел Sakovich Pellet Universal 20 кВт',
            'slug' => 'sakovich-pellet-universal-20-bare-test',
            'sku' => 'SAKOVICH-PU-20-BARE',
            'price' => 3500,
            'is_active' => true,
        ]);
        $bundle = Product::create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'Пеллетный котел Sakovich Pellet Universal 20 с горелкой KIPI Rotary и бункером',
            'slug' => 'sakovich-pellet-universal-20-kipi-bundle-test',
            'sku' => 'SAKOVICH-PU-20-BUNDLE',
            'price' => 11300,
            'is_active' => true,
        ]);
        $supplier = Supplier::create(['name' => 'Сантехсклад', 'code' => 'santehsklad']);
        SupplierProduct::create([
            'supplier_id' => $supplier->id,
            'product_id' => $bundle->id,
            'product_sku' => $bundle->sku,
            'supplier_article' => 'SANTEHSKLAD-PELLET-UNIVERSAL-20',
            'supplier_article_normalized' => 'PELLET-UNIVERSAL-20',
            'supplier_name' => 'Пеллетный котел Sakovich Pellet Universal 20 кВт',
            'price' => 2772,
            'price_byn' => 2772,
            'currency' => 'BYN',
            'match_status' => 'matched',
        ]);

        $this->artisan('supplier:sync-santehsklad-pricelist', ['--apply' => true])
            ->assertSuccessful();

        $offer = SupplierProduct::query()
            ->where('supplier_id', $supplier->id)
            ->where('supplier_article_normalized', 'PELLET-UNIVERSAL-20')
            ->firstOrFail();
        $this->assertSame($bareBoiler->id, $offer->product_id);
        $this->assertSame('3600.00', $bareBoiler->fresh()->price);
        $this->assertSame('11300.00', $bundle->fresh()->price);
    }

    public function test_it_links_exact_cards_updates_all_exact_duplicates_and_never_invents_stock(): void
    {
        $brand = Brand::create(['name' => 'Sakovich', 'slug' => 'sakovich-test', 'is_active' => true]);
        $category = Category::create(['name' => 'Котлы', 'slug' => 'santehsklad-test']);
        $detailed = Product::create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'Твердотопливный котел Sakovich Standart 12',
            'slug' => 'sakovich-standart-12-detailed-test',
            'sku' => 'KOTLOV-SAKOVICH-12',
            'price' => 1950,
            'content' => str_repeat('Подробное описание ', 100),
            'images' => ['image-1.jpg'],
            'is_active' => true,
            'availability_status' => Product::AVAILABILITY_IN_STOCK,
            'requires_price_confirmation' => true,
        ]);
        $duplicate = Product::create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'Твердотопливный котел Sakovich Standart 12 кВт (сталь 4 мм)',
            'slug' => 'sakovich-standart-12-duplicate-test',
            'sku' => 'PS-011.212',
            'price' => 2050,
            'is_active' => true,
            'availability_status' => Product::AVAILABILITY_CHECK,
        ]);
        $praktik = Product::create([
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'name' => 'Пеллетный котел Sakovich Pellet Standart 15 с горелкой Praktik и бункером',
            'slug' => 'sakovich-pellet-standart-praktik-15-test',
            'sku' => 'SAKOVICH-PRAKTIK-15',
            'price' => 6600,
            'is_active' => true,
            'availability_status' => Product::AVAILABILITY_CHECK,
        ]);
        $accessory = Product::create([
            'category_id' => $category->id,
            'name' => 'Регулятор тяги ICMA',
            'slug' => 'regulyator-tyagi-icma-test',
            'sku' => 'ICMA-DRAFT-TEST',
            'price' => 130,
            'is_active' => true,
            'availability_status' => Product::AVAILABILITY_CHECK,
        ]);

        $this->artisan('supplier:sync-santehsklad-pricelist', ['--dry-run' => true])
            ->expectsOutput('metric.santehsklad.rows=103')
            ->expectsOutput('metric.santehsklad.matched=3')
            ->expectsOutput('metric.santehsklad.unmatched=100')
            ->expectsOutput('metric.santehsklad.duplicate_card_groups=1')
            ->expectsOutput('metric.santehsklad.invalid_price_pairs=0')
            ->assertSuccessful();
        $this->assertDatabaseMissing('suppliers', ['code' => 'santehsklad']);

        $this->artisan('supplier:sync-santehsklad-pricelist', [
            '--apply' => true,
            '--sync-retail-prices' => true,
        ])->assertSuccessful();

        $supplier = Supplier::where('code', 'santehsklad')->firstOrFail();
        $this->assertTrue(collect($supplier->communication_channels)->contains(
            fn (array $channel): bool => ($channel['value'] ?? null) === '+375295155377'
                && ($channel['name'] ?? null) === 'Приём заявок'
        ));
        $this->assertSame(103, $supplier->supplierProducts()->count());
        $offer = $supplier->supplierProducts()->where('supplier_article_normalized', 'STANDART-12')->firstOrFail();
        $this->assertSame($detailed->id, $offer->product_id);
        $this->assertSame('1732.50', $offer->price_byn);
        $this->assertFalse($offer->in_stock);
        $this->assertNull($offer->stock_quantity);
        $this->assertSame('unknown', $offer->stock_status);
        $this->assertNull($offer->last_stock_synced_at);

        $this->assertSame('2250.00', $detailed->fresh()->price);
        $this->assertSame('2250.00', $duplicate->fresh()->price);
        $this->assertFalse($detailed->fresh()->requires_price_confirmation);
        $this->assertSame(Product::AVAILABILITY_CHECK, $detailed->fresh()->effectiveAvailabilityStatus());
        $this->assertSame('6800.00', $praktik->fresh()->price);
        $this->assertSame('150.00', $accessory->fresh()->price);
    }

    public function test_it_can_create_and_link_every_current_pricelist_row_without_inventing_stock(): void
    {
        foreach ([
            'tverdotoplivnye' => 'Твердотопливные котлы',
            'kotly-na-pelletah' => 'Пеллетные котлы',
            'burzhuiki-pechi' => 'Отопительные печи',
            'pelletnye-gorelki' => 'Пеллетные горелки',
            'komplektuyushhie-dlya-otopleniya' => 'Комплектующие',
        ] as $slug => $name) {
            Category::query()->firstOrCreate(['slug' => $slug], ['name' => $name, 'is_active' => true]);
        }
        $productCountBefore = Product::query()->count();

        $this->artisan('supplier:sync-santehsklad-pricelist', [
            '--apply' => true,
            '--sync-retail-prices' => true,
            '--create-missing-products' => true,
        ])
            ->expectsOutput('metric.santehsklad.unlinked=0')
            ->expectsOutput('metric.santehsklad.products_created=103')
            ->assertSuccessful();

        $supplier = Supplier::query()->where('code', 'santehsklad')->firstOrFail();
        $this->assertSame(103, $supplier->supplierProducts()->whereNotNull('product_id')->count());
        $this->assertSame($productCountBefore + 103, Product::query()->count());
        $this->assertSame(0, $supplier->supplierProducts()->whereHas('product', fn ($query) => $query->where('in_stock', true))->count());

        $legacyBurner = $supplier->supplierProducts()
            ->where('supplier_article_normalized', 'ACCESSORY-22C200B9E5E180B28724')
            ->firstOrFail();
        $this->assertStringContainsString('KIPI Rotary 4–16 кВт', $legacyBurner->product->name);
        $this->assertStringContainsString('KIPI Rotary 5-16 кВт', $legacyBurner->supplier_name);
        $this->assertSame(Product::AVAILABILITY_CHECK, $legacyBurner->product->availability_status);
        $this->assertStringNotContainsString('прайс', $legacyBurner->product->short_description);
        $this->assertStringNotContainsString('прайс', $legacyBurner->product->content);
        $this->assertStringNotContainsString('прайс', $legacyBurner->product->meta_description);
    }

    public function test_it_enriches_only_weak_linked_cards_without_changing_price_or_stock(): void
    {
        foreach ([
            'tverdotoplivnye' => 'Твердотопливные котлы',
            'kotly-na-pelletah' => 'Пеллетные котлы',
            'burzhuiki-pechi' => 'Отопительные печи',
            'pelletnye-gorelki' => 'Пеллетные горелки',
            'komplektuyushhie-dlya-otopleniya' => 'Комплектующие',
        ] as $slug => $name) {
            Category::query()->firstOrCreate(['slug' => $slug], ['name' => $name, 'is_active' => true]);
        }

        $this->artisan('supplier:sync-santehsklad-pricelist', [
            '--apply' => true,
            '--create-missing-products' => true,
            '--enrich-content' => true,
        ])
            ->expectsOutput('metric.santehsklad.products_enriched=103')
            ->assertSuccessful();

        $supplier = Supplier::query()->where('code', 'santehsklad')->firstOrFail();
        $standart = $supplier->supplierProducts()
            ->where('supplier_article_normalized', 'STANDART-12')
            ->firstOrFail()
            ->product;

        $this->assertGreaterThan(700, mb_strlen(strip_tags($standart->content)));
        $this->assertStringContainsString('Назначение и особенности', $standart->content);
        $this->assertStringNotContainsString('прайс', $standart->content);
        $this->assertStringNotContainsString('Цена поставщика', $standart->meta_description);
        $this->assertStringContainsString('Твердотопливный', collect($standart->specs)->pluck('value')->implode(' '));
        $this->assertStringContainsString('domtepla.by', $standart->content_source_url);
        $this->assertNotEmpty($standart->images);
        $this->assertSame('2250.00', $standart->price);
        $this->assertFalse($standart->in_stock);
        $this->assertSame(Product::AVAILABILITY_CHECK, $standart->availability_status);

        $controller = $supplier->supplierProducts()
            ->where('supplier_name', 'like', '%DM320%')
            ->firstOrFail()
            ->product;
        $this->assertStringContainsString('Контроллер для автоматического управления', $controller->short_description);
        $this->assertStringNotContainsString('Наддувный вентилятор', $controller->short_description);

        $detailedContent = str_repeat('Уже заполненное экспертное описание. ', 30);
        $standart->forceFill([
            'content' => $detailedContent,
            'images' => [],
        ])->save();
        $this->artisan('supplier:sync-santehsklad-pricelist', [
            '--apply' => true,
            '--enrich-content' => true,
        ])->assertSuccessful();
        $this->assertSame($detailedContent, $standart->fresh()->content);
        $this->assertNotEmpty($standart->fresh()->images);
    }
}
