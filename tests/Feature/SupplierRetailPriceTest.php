<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductRetailProposal;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Pricing\SupplierRetailPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Fresh matched stock and recommended retail remove the hold; uncertain offers keep manual review. */
class SupplierRetailPriceTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $bereg;

    private Supplier $other;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bereg = Supplier::query()->where('code', 'chisty_bereg')->firstOrFail();
        $this->bereg->update(['is_active' => true]);
        $this->other = Supplier::query()->create(['code' => 'retail-test-other', 'name' => 'Другой поставщик', 'is_active' => true]);
        $this->category = Category::query()->create(['name' => 'Баки', 'slug' => 'baki-retail-test', 'is_active' => true]);
    }

    private function card(float $price, bool $held = false, array $attributes = []): Product
    {
        return Product::query()->create($attributes + ['category_id' => $this->category->id, 'name' => 'Бак '.uniqid(), 'slug' => uniqid('bak-'),
            'price' => $price, 'requires_price_confirmation' => $held, 'is_active' => true]);
    }

    private function offer(Product $card, Supplier $supplier, float $purchase, ?float $rrc, array $raw = [], string $status = 'in_stock'): SupplierProduct
    {
        return SupplierProduct::query()->create(['supplier_id' => $supplier->id, 'product_id' => $card->id, 'supplier_article' => uniqid('a'),
            'price_byn' => $purchase, 'in_stock' => $status === 'in_stock', 'stock_status' => $status, 'match_status' => 'matched',
            'match_confidence' => 'maker_code', 'raw' => $raw + ['retail' => $rrc]]);
    }

    private function rule(): SupplierRetailPrice
    {
        return app(SupplierRetailPrice::class);
    }

    public function test_one_supplier_with_a_recommended_retail_sets_the_price(): void
    {
        $card = $this->card(100);
        $offer = $this->offer($card, $this->bereg, 90, 120);

        $result = $this->rule()->apply($card, 'test');

        $this->assertSame('updated', $result['action']);
        $this->assertSame(['price' => 120.0, 'basis' => 'rrc', 'supplier_id' => $this->bereg->id, 'supplier_product_id' => $offer->id], $result['candidate']);
        $this->assertSame(120.0, (float) $card->fresh()->price);
        $this->assertSame('unchanged', $this->rule()->apply($card->fresh(), 'test')['action']);
    }

    public function test_several_suppliers_give_the_minimum_even_when_it_is_another_suppliers(): void
    {
        $card = $this->card(130);
        $this->offer($card, $this->bereg, 90, 120);
        $cheaper = $this->offer($card, $this->other, 88, 105, status: 'preorder');      // on order counts
        $this->offer($card, $this->other, 70, 100, status: 'out_of_stock');             // not available: left out
        $this->offer($card, $this->other, 40, 400);                                     // ten times the purchase: another currency, left out

        $result = $this->rule()->apply($card, 'test');

        $this->assertSame('updated', $result['action']);
        $this->assertSame($this->other->id, $result['candidate']['supplier_id']);
        $this->assertSame($cheaper->id, $result['candidate']['supplier_product_id']);
        $this->assertSame(105.0, (float) $card->fresh()->price);
    }

    public function test_a_supplier_without_margin_counts_with_its_market_price_and_without_it_not_at_all(): void
    {
        $card = $this->card(150);
        $this->offer($card, $this->bereg, 84.74, 84.74, ['market_price' => 100.8]);
        $this->offer($card, $this->other, 95, 140);
        $result = $this->rule()->apply($card, 'test');
        $this->assertSame(['price' => 100.8, 'basis' => 'market'], array_intersect_key($result['candidate'], ['price' => 1, 'basis' => 1]));
        $this->assertSame(100.8, (float) $card->fresh()->price);

        // No margin, no market price: the supplier is left out; with no other supplier the price stays.
        $lonely = $this->card(84.74);
        $this->offer($lonely, $this->bereg, 84.74, 84.74);
        $this->offer($lonely, $this->other, 60, null);
        $this->assertSame('no_candidate', $this->rule()->apply($lonely, 'test')['action']);
        $this->assertSame(84.74, (float) $lonely->fresh()->price);
    }

    public function test_held_card_keeps_price_and_hold_and_gets_one_proposal_a_manager_decides(): void
    {
        $card = $this->card(100, held: true);
        $offer = $this->offer($card, $this->bereg, 90, 120);
        $this->offer($card, $this->other, 95, 125);

        $result = $this->rule()->apply($card, 'supplier:sync-chisty-bereg');

        $this->assertSame('proposed', $result['action']);
        $card->refresh();
        $this->assertSame(100.0, (float) $card->price);
        $this->assertTrue($card->requires_price_confirmation);
        $proposal = $card->openRetailProposal;
        $this->assertSame(['100.00', '120.00', $this->bereg->id, $offer->id, 'rrc', 'supplier:sync-chisty-bereg'],
            [$proposal->current_price, $proposal->proposed_price, $proposal->supplier_id, $proposal->supplier_product_id, $proposal->basis, $proposal->source]);

        // The minimum equal to the held price is no proposal: nothing to decide on the price.
        $same = $this->card(120, held: true);
        $this->offer($same, $this->bereg, 90, 120);
        $this->assertSame('held_unchanged', $this->rule()->apply($same, 'test')['action']);
        $this->assertNull($same->fresh()->openRetailProposal);
        $this->assertTrue($same->fresh()->requires_price_confirmation);

        // A manager applies it: the price is set and the hold is lifted by a person.
        $manager = User::factory()->create();
        $this->rule()->accept($proposal, $manager->id);
        $card->refresh();
        $this->assertSame(120.0, (float) $card->price);
        $this->assertFalse($card->requires_price_confirmation);
        $this->assertSame('applied', $proposal->fresh()->state);
        $this->assertNull($card->openRetailProposal()->first());
    }

    public function test_repeat_keeps_one_proposal_updates_it_on_new_numbers_and_respects_a_dismissal(): void
    {
        $card = $this->card(100, held: true);
        $offer = $this->offer($card, $this->bereg, 90, 120);

        $first = $this->rule()->apply($card, 'test')['proposal_id'];
        $stamp = ProductRetailProposal::query()->findOrFail($first)->updated_at;
        $this->travel(1)->hours();
        $this->assertSame($first, $this->rule()->apply($card->fresh(), 'test')['proposal_id']);
        $this->assertSame(1, ProductRetailProposal::query()->count());
        $this->assertTrue($stamp->equalTo(ProductRetailProposal::query()->findOrFail($first)->updated_at), 'a repeat writes nothing');

        // New РРЦ next day: the same open proposal now says 118.
        $offer->forceFill(['raw' => ['retail' => 118]])->save();
        $this->assertSame($first, $this->rule()->apply($card->fresh(), 'test')['proposal_id']);
        $this->assertSame(1, ProductRetailProposal::query()->count());
        $this->assertSame('118.00', ProductRetailProposal::query()->findOrFail($first)->proposed_price);

        // Dismissed: the same numbers do not come back; other numbers make a new proposal.
        $manager = User::factory()->create();
        $this->rule()->dismiss(ProductRetailProposal::query()->findOrFail($first), $manager->id);
        $this->rule()->apply($card->fresh(), 'test');
        $this->assertNull($card->fresh()->openRetailProposal);
        $offer->forceFill(['raw' => ['retail' => 115]])->save();
        $this->rule()->apply($card->fresh(), 'test');
        $this->assertSame('115.00', $card->fresh()->openRetailProposal->proposed_price);
        $this->assertSame(2, ProductRetailProposal::query()->count());
        $this->assertSame(100.0, (float) $card->fresh()->price);
        $this->assertTrue($card->fresh()->requires_price_confirmation);
    }

    public function test_fresh_matched_stock_and_rrc_release_hold_and_beat_old_cheaper_preorder(): void
    {
        $card = $this->card(106.26, held: true);
        $old = $this->offer($card, $this->other, 95.63, 106.26, status: 'preorder');
        $old->forceFill(['last_synced_at' => now()->subMonth()])->save();
        $fresh = $this->offer($card, $this->bereg, 99.97, 132.52);
        $fresh->forceFill(['stock_quantity' => 19, 'last_synced_at' => now(), 'last_stock_synced_at' => now()])->save();
        $proposal = ProductRetailProposal::create(['product_id' => $card->id, 'supplier_id' => $this->other->id,
            'supplier_product_id' => $old->id, 'current_price' => 100, 'proposed_price' => 106.26,
            'basis' => 'rrc', 'source' => 'test', 'state' => ProductRetailProposal::OPEN]);
        $this->assertSame('updated', $this->rule()->apply($card, 'test')['action']);
        $card->refresh();
        $this->assertFalse($card->requires_price_confirmation);
        $this->assertSame(132.52, (float) $card->price);
        $this->assertTrue($card->hasVerifiedPublicPrice());
        $this->assertTrue($card->canBeAddedToCart());
        $this->assertSame('superseded', $proposal->fresh()->state);
        $this->assertSame('unchanged', $this->rule()->apply($card->fresh(), 'test')['action']);
        $this->assertSame(1, ProductRetailProposal::where('product_id', $card->id)->count());
        $this->assertSame(19, $fresh->fresh()->stock_quantity);
        $this->assertSame(99.97, (float) $fresh->fresh()->price_byn);
    }

    public function test_same_confirmed_price_clears_hold_without_changing_price(): void
    {
        $card = $this->card(120, held: true);
        $offer = $this->offer($card, $this->bereg, 90, 120);
        $offer->forceFill(['stock_quantity' => 2, 'last_synced_at' => now()])->save();
        $this->assertSame('unchanged', $this->rule()->apply($card, 'test')['action']);
        $this->assertFalse($card->fresh()->requires_price_confirmation);
        $this->assertSame(120.0, (float) $card->fresh()->price);
        $this->assertDatabaseCount('product_retail_proposals', 0);
    }

    public function test_unverified_stock_price_or_match_cannot_release_hold(): void
    {
        foreach ([['stock_quantity' => null], ['stock_quantity' => 0],
            ['last_stock_synced_at' => now()->subDays(30)], ['last_synced_at' => now()->subDays(30)],
            ['match_status' => 'ignored'], ['match_confidence' => 'brand_assignment'], ['price_byn' => 130],
        ] as $override) {
            $card = $this->card(120, held: true);
            $offer = $this->offer($card, $this->bereg, 90, 120);
            $offer->forceFill(array_replace(['stock_quantity' => 2, 'last_synced_at' => now(),
                'last_stock_synced_at' => now()], $override))->save();
            $this->rule()->apply($card, 'test');
            $this->assertTrue($card->fresh()->requires_price_confirmation);
        }
    }

    public function test_price_from_1c_or_a_running_sale_is_not_touched(): void
    {
        $onec = $this->card(100, attributes: ['onec_retail_byn' => 100]);
        $this->offer($onec, $this->bereg, 90, 120);
        $this->assertSame('onec', $this->rule()->apply($onec, 'test')['action']);
        $this->assertSame(100.0, (float) $onec->fresh()->price);

        $sale = $this->card(80, attributes: ['is_sale' => true, 'sale_ends_at' => now()->addDays(3), 'price_old' => 100]);
        $this->offer($sale, $this->bereg, 60, 100);
        $this->assertSame('sale', $this->rule()->apply($sale, 'test')['action']);
        $this->assertSame(80.0, (float) $sale->fresh()->price);
    }
}
