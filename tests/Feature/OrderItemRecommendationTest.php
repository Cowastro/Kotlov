<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Category;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\OneCItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Orders\OrderItemPublicSources;
use App\Services\Orders\OrderItemRecommendation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OrderItemRecommendationTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private Product $product;

    private OrderItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        config(['services.serper.key' => '']);
        $this->actor = User::factory()->create(['role' => 'manager', 'is_crm_user' => true, 'is_active' => true]);
        $category = Category::create(['name' => 'Затворы', 'slug' => 'recommend-valves', 'parent_id' => 0]);
        $this->product = Product::create(['category_id' => $category->id, 'name' => 'Затвор DN50 PN16 PTFE двойного действия', 'slug' => 'recommend-valve', 'sku' => 'VALVE-50', 'price' => 200, 'is_active' => true, 'is_archived' => false]);
        $order = Order::create(['number' => 'ORD-READ-ONLY', 'status' => 'checking', 'manager_id' => $this->actor->id, 'customer_name' => 'PRIVATE CUSTOMER', 'customer_phone' => '+375290000000', 'comment' => 'PRIVATE ORDER NOTES', 'delivery_type' => 'pickup', 'payment_type' => 'cash', 'payment_status' => 'pending', 'subtotal' => 400, 'total' => 400]);
        $this->item = OrderItem::create(['order_id' => $order->id, 'product_id' => $this->product->id, 'product_name' => $this->product->name, 'product_sku' => $this->product->sku, 'quantity' => 2, 'price' => 200, 'total' => 400]);
    }

    private function offer(string $code, array $attributes = [], array $supplierAttributes = []): IntegrationProduct
    {
        $supplier = Supplier::create(array_merge(['name' => 'Supplier '.$code, 'code' => $code, 'is_active' => true], $supplierAttributes));
        $source = IntegrationSource::create(['supplier_id' => $supplier->id, 'code' => 'recommend-'.$code, 'name' => 'Feed '.$code, 'driver' => 'api', 'is_active' => true, 'price_currency' => 'BYN', 'settings' => ['b2b_price_role' => 'purchase', 'stock_validity_minutes' => 60]]);

        return IntegrationProduct::withoutEvents(fn () => IntegrationProduct::create(array_merge(['integration_source_id' => $source->id, 'product_id' => $this->product->id, 'external_id' => $code, 'external_sku' => 'SUPPLIER-50', 'name' => $this->product->name, 'match_status' => 'matched', 'match_method' => 'manual', 'stock_quantity' => 12, 'stock_confirmed_at' => now(), 'price_byn' => 100, 'price_currency' => 'BYN', 'price_tax_mode' => 'inclusive', 'last_offer_seen_at' => now()], $attributes)));
    }

    private function preview(): array
    {
        return app(OrderItemRecommendation::class)->preview($this->item->id, $this->actor);
    }

    public function test_exact_existing_suppliers_are_ranked_without_any_writes_or_external_search(): void
    {
        config(['services.serper.key' => 'fixture-only']);
        $best = $this->offer('best');
        $this->offer('backup', ['price_byn' => 110]);
        $this->offer('unverified', ['match_method' => 'fuzzy_name', 'price_byn' => 1]);
        $this->offer('inactive', [], ['is_active' => false]);
        $other = Product::create(['category_id' => $this->product->category_id, 'name' => 'Дешёвый DN40 EPDM', 'sku' => 'WRONG-40', 'slug' => 'wrong-40', 'price' => 1]);
        $this->product->analogProducts()->attach($other->id);
        $before = $this->item->fresh()->getAttributes();
        $orderBefore = $this->item->order->fresh()->getAttributes();
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (! preg_match('/^\s*(select|pragma)/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $result = $this->preview();
        $this->assertSame($best->source->supplier_id, $result['recommended']['supplier_id']);
        $this->assertNotNull($result['alternative']);
        $this->assertCount(2, $result['offers']);
        $this->assertCount(2, $result['excluded']);
        $this->assertSame(100.0, $result['recommended']['purchase_price']);
        $this->assertSame(50.0, $result['recommended']['margin_percent']);
        $this->assertStringContainsString('срок', $result['question']);
        foreach (['PRIVATE', 'Supplier', '100,00', 'марж', 'закуп'] as $private) {
            $this->assertStringNotContainsString($private, $result['client_draft']);
        }
        $this->assertSame($result, $this->preview());
        $this->assertSame([], $writes);
        $this->assertSame($before, $this->item->fresh()->getAttributes());
        $this->assertSame($orderBefore, $this->item->order->fresh()->getAttributes());
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_price_refresh_does_not_refresh_stale_stock_and_unknown_quantity_is_not_one(): void
    {
        $this->offer('stale', ['stock_confirmed_at' => now()->subDays(2)]);
        $this->offer('unknown', ['stock_quantity' => null]);
        $this->offer('too-few', ['stock_quantity' => 1]);
        $this->offer('future', ['stock_confirmed_at' => now()->addHour()]);
        $result = $this->preview();
        $this->assertNull($result['recommended']);
        $this->assertNull($result['offers'][0]['quantity']);
        $this->assertNull($result['offers'][1]['quantity']);
        $this->assertNull($result['offers'][3]['quantity']);
        $this->assertSame('unavailable', $result['external']['status']);
        Http::assertNothingSent();
    }

    public function test_price_requires_confirmed_tax_currency_role_and_date_and_low_margin_is_flagged(): void
    {
        $this->offer('low-margin', ['price_byn' => 199]);
        $this->offer('unknown-tax', ['price_tax_mode' => null]);
        $this->offer('old-price', ['last_offer_seen_at' => now()->subDays(2)]);
        $retail = $this->offer('retail');
        $retail->source->update(['settings' => ['b2b_price_role' => 'sale']]);
        $result = $this->preview();
        $this->assertFalse($result['offers'][0]['sufficient']);
        $this->assertStringContainsString('Маржа', $result['offers'][0]['warning']);
        foreach (array_slice($result['offers'], 1) as $row) {
            $this->assertNull($row['purchase_price']);
        }
    }

    public function test_exact_tokens_are_required_and_dn50_is_not_dn500(): void
    {
        $this->product->update(['name' => 'Затвор DN500 PN16 PTFE двойного действия']);
        $this->offer('mismatch');
        $result = $this->preview();
        $this->assertNull($result['recommended']);
        $this->assertStringContainsString('DN50', $result['question']);
        Http::assertNothingSent();
    }

    public function test_missing_exact_identity_or_quantity_produces_one_question_without_search(): void
    {
        $this->item->update(['product_sku' => null]);
        $result = $this->preview();
        $this->assertStringContainsString('артикул', $result['question']);
        $this->assertSame([], $result['offers']);
        DB::table('order_items')->where('id', $this->item->id)->update(['product_sku' => $this->product->sku, 'quantity' => 0]);
        $this->assertStringContainsString('количество', $this->preview()['question']);
        Http::assertNothingSent();
    }

    public function test_public_fallback_sends_only_public_catalog_fields_and_does_not_contact_results(): void
    {
        config(['services.serper.key' => 'fixture-only']);
        Http::fake(['google.serper.dev/search' => Http::response(['organic' => [
            ['title' => 'Public supplier', 'link' => 'https://example.com/product/valve'],
            ['title' => 'unsafe', 'link' => 'http://127.0.0.1/private'],
            ['title' => 'unsafe', 'link' => 'https://user:pass@example.com/'],
        ]])]);
        $supplierCount = Supplier::count();
        $result = $this->preview();
        $this->assertSame('unverified', $result['external']['status']);
        $this->assertCount(1, $result['external']['results']);
        $this->assertNull($result['recommended']);
        $this->assertSame($supplierCount, Supplier::count());
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'https://google.serper.dev/search' && $request->data() === ['q' => $this->product->sku.' '.$this->product->name, 'num' => 3, 'gl' => 'by', 'hl' => 'ru']);
        $html = view('filament.resources.orders.item-recommendations', ['preview' => $result])->render();
        $this->assertStringContainsString('Из интернета — не проверен', $html);
        $this->assertStringContainsString('не подтверждены', $html);
    }

    public function test_public_fallback_is_honest_on_error_or_empty_result_and_rejects_sensitive_query(): void
    {
        config(['services.serper.key' => 'fixture-only']);
        Http::fake(['google.serper.dev/search' => Http::sequence()->push([], 503)->push(['organic' => []])]);
        $this->assertSame('unavailable', $this->preview()['external']['status']);
        $this->assertSame('not_found', $this->preview()['external']['status']);
        $this->product->update(['name' => 'Contact secret@example.com']);
        $this->assertSame('unavailable', app(OrderItemPublicSources::class)->search($this->product)['status']);
        Http::assertSentCount(2);
    }

    public function test_current_user_and_current_owner_are_rechecked_before_exposing_costs(): void
    {
        $this->offer('private-cost');
        $this->item->order->update(['manager_id' => User::factory()->create(['role' => 'manager'])->id]);
        $this->expectException(AuthorizationException::class);
        $this->preview();
    }

    public function test_deactivated_actor_cannot_use_an_old_session(): void
    {
        User::whereKey($this->actor->id)->update(['is_active' => false]);
        $this->expectException(AuthorizationException::class);
        $this->preview();
    }

    public function test_client_cannot_access_procurement(): void
    {
        $this->actor->update(['role' => 'client']);
        $this->expectException(AuthorizationException::class);
        $this->preview();
    }

    public function test_own_stock_subtracts_reserves_and_stale_onec_is_not_replaced_by_exchange_quantity(): void
    {
        $fallback = $this->offer('fallback');
        $source = IntegrationSource::where('code', 'onec')->firstOrFail();
        $source->supplier->update(['is_active' => true]);
        $source->update(['is_active' => true]);
        IntegrationProduct::withoutEvents(fn () => IntegrationProduct::create(['integration_source_id' => $source->id, 'product_id' => $this->product->id, 'external_id' => 'read-only-onec', 'external_sku' => 'ONEC-50', 'name' => $this->product->name, 'match_status' => 'matched', 'match_method' => 'manual_onec_catalog', 'stock_quantity' => 999, 'stock_confirmed_at' => now()]));
        $one = OneCItem::create(['ref_key' => 'read-only-onec', 'product_id' => $this->product->id, 'description' => $this->product->name, 'is_folder' => false, 'deletion_mark' => false, 'stock_on_hand' => 10, 'stock_reserved' => 9, 'stock_synced_at' => now(), 'cost_gross' => 80, 'cost_date' => today()]);
        $result = $this->preview();
        $this->assertSame($fallback->source->supplier_id, $result['recommended']['supplier_id']);
        $this->assertSame(1.0, collect($result['offers'])->firstWhere('own', true)['quantity']);
        $one->update(['stock_reserved' => 7]);
        $this->assertTrue($this->preview()['recommended']['own']);
        $before = $one->fresh()->getAttributes();
        $this->preview();
        $this->assertSame($before, $one->fresh()->getAttributes());
        $one->update(['stock_synced_at' => now()->subHours(4)]);
        $this->assertNull(collect($this->preview()['offers'])->firstWhere('own', true)['quantity']);
    }

    public function test_legacy_feed_respects_pack_rules_without_increasing_order_quantity(): void
    {
        $supplier = Supplier::firstOrCreate(['code' => 'td_komplekt'], ['name' => 'Комплект', 'is_active' => true]);
        $supplier->update(['is_active' => true]);
        SupplierProduct::create(['supplier_id' => $supplier->id, 'product_id' => $this->product->id, 'product_sku' => $this->product->sku, 'supplier_article' => 'TD-50', 'name' => $this->product->name, 'match_status' => 'matched', 'match_confidence' => 'manual_price_list', 'stock_quantity' => 100, 'in_stock' => true, 'last_stock_synced_at' => now(), 'last_synced_at' => now(), 'price_byn' => 10, 'raw' => ['prop_quantity_min' => '5', 'prop_unit' => 'шт.']]);
        $result = $this->preview();
        $this->assertNull($result['recommended']);
        $this->assertCount(1, $result['offers']);
        $this->assertStringContainsString('минимума', $result['offers'][0]['warning']);
        $this->assertNull($result['offers'][0]['purchase_price']);
        $this->assertSame(2, (int) $this->item->fresh()->quantity);
    }

    public function test_manager_confirmation_requires_explicit_quantity_and_current_active_employee(): void
    {
        $supplier = Supplier::create(['name' => 'Confirmed supplier', 'code' => 'manager-confirmed', 'is_active' => true]);
        $this->item->update(['fulfillment_route' => 'supplier_purchase', 'fulfillment_supplier_id' => $supplier->id, 'fulfillment_confirmed_by' => $this->actor->id, 'fulfillment_confirmed_at' => now(), 'fulfillment_availability_status' => 'available', 'fulfillment_available_quantity' => null]);
        $this->assertNull($this->preview()['recommended']);
        $this->assertNull($this->preview()['offers'][0]['quantity']);
        $this->item->update(['fulfillment_available_quantity' => 2, 'fulfillment_expected_date' => today()->addDays(2)]);
        $result = $this->preview();
        $this->assertSame('Подтверждено менеджером', $result['recommended']['evidence_type']);
        $this->assertNull($result['question']);
        $this->assertNotNull($result['recommended']['expected_date']);
    }

    public static function debugModes(): array
    {
        return ['debug disabled' => [false], 'debug enabled' => [true]];
    }

    #[DataProvider('debugModes')]
    public function test_modal_rejects_an_item_from_another_order(bool $debug): void
    {
        config(['app.debug' => $debug]);
        $otherOrder = $this->item->order->replicate();
        $otherOrder->number = 'ORD-OTHER-READ';
        $otherOrder->save();
        $otherItem = $this->item->replicate();
        $otherItem->order_id = $otherOrder->id;
        $otherItem->save();
        $this->actingAs($this->actor);
        $page = Livewire::test(ViewOrder::class, ['record' => $this->item->order_id])->mountAction('itemRecommendations');
        $components = $page->instance()->getSchema('mountedActionSchema0')->getComponents();
        $components[0]->state($otherItem->id);
        try {
            $components[1]->getContent();
            $this->fail('A foreign item must not be readable through this order modal.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        // fillForm()/setActionData() also refresh after updating: an intentional 403
        // has no next snapshot, so do not issue a second request after rejection.
        $page = Livewire::test(ViewOrder::class, ['record' => $this->item->order_id])
            ->mountAction('itemRecommendations')->assertActionMounted('itemRecommendations');
        foreach (['data', 'memo', 'checksum'] as $key) {
            $this->assertArrayHasKey($key, $page->snapshot);
        }
        $before = $this->item->fresh()->getAttributes();
        $foreignBefore = $otherItem->fresh()->getAttributes();
        $orderBefore = $this->item->order->fresh()->getAttributes();
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (! preg_match('/^\s*(select|pragma|show|describe|explain)/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $page->set('mountedActions.0.data.item_id', $otherItem->id)->assertForbidden();
        $this->assertSame([], $writes);
        $this->assertSame($before, $this->item->fresh()->getAttributes());
        $this->assertSame($foreignBefore, $otherItem->fresh()->getAttributes());
        $this->assertSame($orderBefore, $this->item->order->fresh()->getAttributes());
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }

    public function test_manager_modal_opens_the_read_only_preview(): void
    {
        $this->offer('modal');
        $this->actingAs($this->actor);
        $page = Livewire::test(ViewOrder::class, ['record' => $this->item->order_id])
            ->assertActionVisible('itemRecommendations')
            ->mountAction('itemRecommendations')
            ->assertStatus(200)
            ->assertActionMounted('itemRecommendations')
            ->assertHasNoActionErrors();
        $page->setActionData(['item_id' => $this->item->id])->assertStatus(200);
        $action = $page->instance()->getMountedAction();
        $this->assertSame('Рекомендации по позиции — только просмотр', $action->getModalHeading());
        $this->assertNull($action->getModalSubmitAction());
        // Filament renders modal updates as a partial rather than in Livewire's full-page test HTML.
        $html = $page->instance()->getSchema('mountedActionSchema0')->toHtml();
        $this->assertStringContainsString('Supplier modal', $html);
        $this->assertStringContainsString('Клиентский черновик — не отправлен', $html);
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }
}
