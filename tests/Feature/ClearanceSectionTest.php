<?php

namespace Tests\Feature;

use App\Console\Commands\PrepareEcokaminClearanceCommand;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductPurchasePriceSource;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class ClearanceSectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Category::query()->firstOrCreate(['slug' => 'pechi-kaminy'], ['name' => 'Печи-камины', 'parent_id' => 0, 'is_active' => true]);
        Brand::query()->updateOrCreate(['slug' => 'ecokamin'], ['name' => 'ЭкоКамин', 'is_active' => true]);
        Supplier::query()->updateOrCreate(['code' => 'sanbusinessgroup'], ['name' => 'СанБизнесГруп', 'currency' => 'BYN', 'currency_rate' => 1, 'is_active' => true]);
    }

    private function drafts()
    {
        return Product::query()->where('sku', 'like', PrepareEcokaminClearanceCommand::SKU_PREFIX.'%')->orderBy('sku')->get();
    }

    /** What a manager does in the admin once availability is confirmed: turns the draft on (the price is already set). */
    private function publish(Product $product, ?float $old = null): Product
    {
        $product->forceFill(['is_active' => true, 'price_old' => $old, 'availability_status' => Product::AVAILABILITY_IN_STOCK])->save();

        return $product->fresh();
    }

    public function test_dry_run_writes_nothing_and_apply_creates_five_hidden_drafts_once(): void
    {
        $this->artisan('catalog:prepare-ecokamin-clearance')->assertSuccessful();
        $this->assertCount(0, $this->drafts());

        $this->artisan('catalog:prepare-ecokamin-clearance --apply')->assertSuccessful();
        $drafts = $this->drafts();
        $this->assertCount(5, $drafts);
        foreach ($drafts as $draft) {
            $this->assertFalse((bool) $draft->is_active, $draft->sku.' is a draft');
            $this->assertTrue($draft->is_sale);
            $this->assertSame(Product::SALE_CLEARANCE, $draft->sale_campaign);
            $this->assertNull($draft->sale_ends_at);
            $this->assertGreaterThan(0, (float) $draft->price, 'retail by the ЭкоКамин rule');
            $this->assertNull($draft->price_old, 'no crossed-out price without a real previous one');
            $this->assertFalse((bool) $draft->requires_price_confirmation);
            $this->assertNotEmpty($draft->imagePaths());
        }

        // Two «Мюнхен» with one supplier article stay two cards.
        $munich = $drafts->filter(fn ($p) => str_contains($p->sku, 'MYUNHEN'))->values();
        $this->assertCount(2, $munich);
        $this->assertNotSame($munich[0]->slug, $munich[1]->slug);
        foreach ($munich as $card) {
            $this->assertSame('ПК 174 (РК 174)', collect($card->specs)->firstWhere('key', 'Артикул производителя')['value']);
        }
        // Purchase only for the admin: 39 990 RUB × 3,6661 / 100, as a supplier price document and the manual price.
        $this->assertSame(1466.07, (float) $munich[0]->manual_purchase_price_byn);
        $source = ProductPurchasePriceSource::query()->where('product_id', $munich[0]->id)->sole();
        $this->assertSame('RUB', $source->currency);
        $this->assertSame(39990.0, (float) $source->source_price);
        $this->assertSame(1466.07, (float) $source->price_byn);
        $this->assertSame(5, ProductPurchasePriceSource::query()->count());
        $this->assertSame(0, SupplierProduct::query()->whereIn('product_id', $drafts->pluck('id'))->count(), 'no feed link for a sync to touch');

        // A rerun keeps the drafts (and the admin's edits) as they are.
        $munich[0]->forceFill(['name' => 'Изменено в админке'])->save();
        $this->artisan('catalog:prepare-ecokamin-clearance --apply')->assertSuccessful();
        $this->assertCount(5, $this->drafts());
        $this->assertSame('Изменено в админке', $munich[0]->fresh()->name);
    }

    public function test_retail_is_the_ecokamin_rule_with_vat_and_without_transport(): void
    {
        // Dealer price = retail − 25 % (the ЭкоКамин sync): 39 990 ÷ 0,75 = 53 320 RUB.
        $this->assertSame(53320.0, PrepareEcokaminClearanceCommand::retailRub(39990));
        // НБРБ unreachable in tests: the rate recorded with the XLSX, 3,6661 BYN per 100 RUB.
        $this->artisan('catalog:prepare-ecokamin-clearance --apply')->assertSuccessful();
        $price = fn (string $key) => (float) Product::query()->where('sku', PrepareEcokaminClearanceCommand::SKU_PREFIX.$key)->value('price');
        $this->assertSame(1954.76, $price('MYUNHEN-PEREMYCHKI-1')); // 53 320 × 0,036661
        $this->assertSame(1954.76, $price('MYUNHEN-PEREMYCHKI-2'));
        $this->assertSame(6842.90, $price('TOKIO-1'));             // 186 653,33 × 0,036661
        $this->assertSame(6842.90, $price('TOKIO-2'));
        $this->assertSame(3910.02, $price('SOFIYA-BAROKKO'));      // 106 653,33 × 0,036661
    }

    public function test_page_shows_only_published_items_in_byn_without_wholesale_or_invented_old_price(): void
    {
        $this->artisan('catalog:prepare-ecokamin-clearance --apply')->assertSuccessful();

        // Drafts only: the page stays, says so and is not indexed; /akcii has no block.
        $this->get('/rasprodazha')->assertOk()->assertSee('Сейчас позиций в распродаже нет')->assertSee('noindex, follow', false);
        $this->get('/akcii')->assertOk()->assertDontSee('Смотреть распродажу');

        $drafts = $this->drafts();
        $munich = $this->publish($drafts->first(fn ($p) => str_contains($p->sku, 'MYUNHEN-PEREMYCHKI-1')));
        $sofia = $this->publish($drafts->first(fn ($p) => str_contains($p->sku, 'SOFIYA')), 5600);

        $html = $this->get('/rasprodazha')->assertOk()->assertSee($munich->name)->assertSee($sofia->name)->getContent();
        $this->assertStringContainsString('2 позиции в распродаже', $html);
        $this->assertStringNotContainsString('noindex', $html);
        $this->assertStringContainsString('1 954.76', $html);
        $this->assertStringContainsString('BYN', $html);
        // Hidden drafts and the wholesale price never reach the buyer.
        $this->assertStringNotContainsString('Токио', $html);
        foreach (['39990', '39 990', '1466', '1 466', 'RUB', 'руб.'] as $wholesale) {
            $this->assertStringNotContainsString($wholesale, $html, $wholesale);
        }
        // A crossed-out price only where a real previous price is set: Sofia, not Munich.
        $this->assertSame(1, substr_count($html, '5 600'));
        $this->assertTrue($munich->isClearance() && $munich->isPublicSale());
        $this->assertNull($munich->discount_percent ?: null);
        $this->assertStringContainsString('Распродажа', $html);

        $this->get('/akcii')->assertOk()->assertSee('Смотреть распродажу')->assertSee('ОСТАТКИ · 2 ШТ.');

        // The card page: BYN price, no wholesale.
        $card = $this->get('/pechi-kaminy/'.$munich->slug)->assertOk()->getContent();
        $this->assertStringContainsString('1 954.76', $card);
        foreach (['39990', '39 990', '1466', '1 466'] as $wholesale) {
            $this->assertStringNotContainsString($wholesale, $card, $wholesale);
        }
    }

    public function test_published_item_goes_to_the_cart_and_an_ended_clearance_leaves_the_page(): void
    {
        $this->artisan('catalog:prepare-ecokamin-clearance --apply')->assertSuccessful();
        $tokio = $this->publish($this->drafts()->first(fn ($p) => str_contains($p->sku, 'TOKIO-1')));

        $this->postJson('/cart/add', ['product_id' => $tokio->id, 'quantity' => 1])->assertOk();
        $this->getJson('/cart/data')->assertOk()->assertJsonFragment(['id' => $tokio->id]);

        // An optional end date in the past takes it out of the section.
        $tokio->forceFill(['sale_ends_at' => now()->subMinute()])->save();
        $this->assertFalse($tokio->fresh()->isClearance());
        $this->get('/rasprodazha')->assertOk()->assertDontSee($tokio->name);
    }

    public function test_other_campaigns_and_plain_sale_items_are_not_in_the_section(): void
    {
        $category = Category::query()->where('slug', 'pechi-kaminy')->firstOrFail();
        $make = fn (array $attributes) => Product::query()->create($attributes + ['category_id' => $category->id, 'name' => 'Товар '.uniqid(), 'slug' => uniqid('p'), 'price' => 1000, 'is_active' => true, 'is_sale' => true]);
        $campaign = $make(['sale_campaign' => 'ecokamin_2026_12', 'sale_ends_at' => now()->addDay()]);
        $plain = $make([]);
        $offSale = $make(['sale_campaign' => Product::SALE_CLEARANCE, 'is_sale' => false]);

        $html = $this->get('/rasprodazha')->assertOk()->getContent();
        foreach ([$campaign, $plain, $offSale] as $product) {
            $this->assertStringNotContainsString($product->name, $html);
        }
    }

    public function test_admin_list_filter_separates_published_items_and_drafts(): void
    {
        $this->artisan('catalog:prepare-ecokamin-clearance --apply')->assertSuccessful();
        $drafts = $this->drafts();
        $published = $this->publish($drafts->first());
        $other = Product::query()->create(['category_id' => $published->category_id, 'name' => 'Не распродажа', 'slug' => 'ne-rasprodazha', 'price' => 10, 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        Livewire::actingAs($admin)->test(ListProducts::class)
            ->filterTable('clearance', true)
            ->assertCanSeeTableRecords([$published])
            ->assertCanNotSeeTableRecords([...$drafts->reject(fn ($p) => $p->is($published))->all(), $other])
            ->filterTable('clearance', false)
            ->assertCanSeeTableRecords($drafts->reject(fn ($p) => $p->is($published)))
            ->assertCanNotSeeTableRecords([$published, $other]);
    }
}
