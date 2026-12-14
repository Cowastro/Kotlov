<?php

namespace Tests\Feature;

use App\Console\Commands\PrepareEcokaminAccessories;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ViewProduct;
use App\Filament\Resources\Products\ProductResource;
use App\Filament\Resources\Products\RelationManagers\AccessoriesRelationManager;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAccessory;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Catalog\ProductAccessories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

final class FireplaceAccessoriesTest extends TestCase
{
    use RefreshDatabase;

    private function card(string $sku, array $extra = []): Product
    {
        $c = Category::firstOrCreate(['slug' => 'accessory-demo'], ['name' => 'Demo', 'is_active' => true]);
        $b = Brand::firstOrCreate(['slug' => 'ecokamin'], ['name' => 'ЭкоКамин']);

        return Product::create($extra + ['sku' => $sku, 'slug' => strtolower($sku), 'name' => $sku, 'category_id' => $c->id, 'brand_id' => $b->id, 'price' => 100, 'is_active' => true, 'is_archived' => false, 'requires_price_confirmation' => false, 'availability_status' => 'check', 'unit' => 'шт']);
    }

    private function link(Product $base, Product $part, array $extra = []): ProductAccessory
    {
        $u = User::factory()->create(['role' => 'manager', 'is_active' => true]);

        return ProductAccessory::create($extra + ['product_id' => $base->id, 'accessory_product_id' => $part->id, 'kind' => 'option', 'compatibility_note' => 'Для точной модели, чёрный, 1230 мм', 'evidence' => 'INTERNAL-SECRET-SUPPLIER-PROOF', 'is_confirmed' => true, 'confirmed_by' => $u->id, 'confirmed_at' => now()]);
    }

    public function test_exact_confirmed_links_render_both_directions_without_internal_evidence(): void
    {
        $base = $this->card('DEMO-BASE');
        $other = $this->card('DEMO-OTHER', ['name' => $base->name]);
        $part = $this->card('DEMO-PART');
        $this->link($base, $part);
        $this->assertCount(1, ProductAccessories::forProduct($base));
        $this->assertCount(0, ProductAccessories::forProduct($other));
        $this->get('/'.$base->category->slug.'/'.$base->slug)->assertOk()->assertSee('Аксессуары и комплектующие для этой модели')->assertSee('DEMO-PART')->assertDontSee('INTERNAL-SECRET-SUPPLIER-PROOF');
        $this->get('/'.$part->category->slug.'/'.$part->slug)->assertOk()->assertSee('Подходит к моделям')->assertSee('DEMO-BASE');
    }

    public function test_unconfirmed_hidden_archived_unpriced_or_inactive_category_parts_are_not_advertised(): void
    {
        $base = $this->card('BASE');
        foreach ([['is_active' => false], ['is_archived' => true], ['price' => 0], ['requires_price_confirmation' => true]] as $i => $extra) {
            $this->link($base, $this->card('PART-'.$i, $extra));
        }
        $part = $this->card('PENDING');
        $this->link($base, $part, ['is_confirmed' => false]);
        $this->assertCount(0, ProductAccessories::forProduct($base));
        $part = $this->card('CATEGORY');
        $this->link($base, $part);
        $part->category->update(['is_active' => false]);
        $this->assertCount(0, ProductAccessories::forProduct($base));
    }

    public function test_self_link_rejected(): void
    {
        $p = $this->card('BASE');
        $this->expectException(ValidationException::class);
        $this->link($p, $p);
    }

    public function test_preparation_preserves_urls_and_prices_and_is_idempotent_without_publication(): void
    {
        Category::firstOrCreate(['slug' => 'kaminy'], ['name' => 'Камины', 'is_active' => true]);
        Supplier::updateOrCreate(['code' => 'sanbusinessgroup'], ['name' => 'Demo', 'is_active' => true]);
        foreach (PrepareEcokaminAccessories::ROWS as $r) {
            foreach ($r[3] as $sku) {
                if (! Product::where('sku', $sku)->exists()) {
                    $this->card($sku);
                }
            }
        }
        $before = Product::pluck('price', 'id')->all();
        $this->artisan('catalog:prepare-ecokamin-accessories')->assertExitCode(0);
        $this->assertFalse(Category::where('slug', 'kozhuhi-dlya-kaminov')->exists());
        $this->artisan('catalog:prepare-ecokamin-accessories', ['--apply' => true])->assertExitCode(0);
        $this->assertEquals($before, Product::whereIn('id', array_keys($before))->pluck('price', 'id')->all());
        $this->assertEquals('Аксессуары и комплектующие для каминов', Category::where('slug', 'aksessuary-kaminy')->value('name'));
        $this->assertSame(6, Product::where('created_via', Product::CREATED_VIA_AWAITING_PHOTOS)->where('sku', 'like', 'ECOKAMIN-%')->count());
        $count = ProductAccessory::count();
        $this->assertSame(10, $count);
        $this->assertSame(0, ProductAccessory::where('is_confirmed', true)->count());
        $this->artisan('catalog:prepare-ecokamin-accessories', ['--apply' => true])->assertExitCode(0);
        $this->assertSame($count, ProductAccessory::count());
    }

    public function test_catalog_admin_can_add_reviewed_link_using_real_relation_manager_action(): void
    {
        $manager = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($manager);
        $base = $this->card('BASE');
        $part = $this->card('PART');
        $test = Livewire::test(AccessoriesRelationManager::class, ['ownerRecord' => $base, 'pageClass' => EditProduct::class])
            ->callTableAction('create', data: ['accessory_product_id' => $part->id, 'kind' => 'option', 'compatibility_note' => 'Точный вариант', 'evidence' => 'Инструкция производителя', 'is_confirmed' => true])->assertHasNoActionErrors();
        $this->assertCount(1, ProductAccessories::forProduct($base));
        $test->callTableAction('create', data: ['accessory_product_id' => $part->id, 'kind' => 'option',
            'compatibility_note' => 'Повтор', 'evidence' => 'Инструкция', 'is_confirmed' => true])
            ->assertHasTableActionErrors(['accessory_product_id' => 'unique']);
        $this->assertSame(1, ProductAccessory::count());
    }

    public function test_operational_manager_cannot_change_compatibility_or_confirm_it(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]));
        $base = $this->card('BASE');
        $this->assertFalse(ProductResource::canEdit($base));
        $this->assertFalse(Gate::allows('create', ProductAccessory::class));
        Livewire::test(AccessoriesRelationManager::class,
            ['ownerRecord' => $base, 'pageClass' => ViewProduct::class])->assertTableActionHidden('create');
        $this->assertSame(0, ProductAccessory::count());
    }
}
