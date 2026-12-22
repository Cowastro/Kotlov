<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EcokaminMunichPk177PriceTest extends TestCase
{
    use RefreshDatabase;

    public function test_card_takes_the_price_of_its_twin_only_instead_of_the_old_one(): void
    {
        $category = Category::create(['name' => 'Печи-камины', 'slug' => 'pechi-kaminy']);
        $card = fn (string $slug, array $extra) => Product::create($extra + ['category_id' => $category->id, 'name' => $slug, 'slug' => $slug, 'sku' => $slug, 'is_active' => true]);
        $card('kamin-ecokamin-myunhen-pristenno-uglovoy-grafit', ['price' => 4109.26, 'price_old' => 4834.40, 'is_sale' => true,
            'sale_campaign' => 'ecokamin-2026-10', 'sale_ends_at' => now()->addDays(9)]);
        $old = $card('kamin-ecokamin-myunhen-uglovoy-grafit-bez-peremyichki', ['price' => 3663]);
        $migration = require database_path('migrations/2026_12_22_160000_price_ecokamin_munich_corner_pk177.php');

        $migration->up();
        $this->assertSame(['4109.26', '4834.40'], [(string) $old->refresh()->price, (string) $old->price_old]);
        $this->assertTrue($old->isPublicSale());

        $old->update(['price' => 5000]);
        $migration->up();
        $this->assertSame('5000.00', (string) $old->refresh()->price);
    }
}
