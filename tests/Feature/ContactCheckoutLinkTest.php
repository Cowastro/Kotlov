<?php

namespace Tests\Feature;

use App\Events\NewOrderCreated;
use App\Filament\Resources\ContactRequests\Pages\ViewContactRequest;
use App\Models\Category;
use App\Models\ContactRequest;
use App\Models\Order;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Crm\ContactCheckoutOffers;
use App\Services\SmsByClient;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ContactCheckoutLinkTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        RateLimiter::clear('form:checkout:127.0.0.1');
        $this->withHeader('User-Agent', 'Mozilla/5.0');
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Event::fake([NewOrderCreated::class]);
        $actor = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->actingAs($actor);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $lead = ContactRequest::create(['name' => 'Synthetic callback', 'phone' => '+375290000011', 'message' => 'Synthetic request', 'status' => 'new', 'source' => 'quick_callback']);
        $category = Category::create(['name' => 'Synthetic valves', 'slug' => 'synthetic-valves', 'is_active' => true]);
        $product = Product::create(['category_id' => $category->id, 'slug' => 'synthetic-thermex-dline-u', 'name' => 'THERMEX dLine U с электроприводом', 'sku' => 'PS-000.17849', 'price' => 250, 'is_active' => true, 'is_archived' => false, 'in_stock' => true, 'availability_status' => Product::AVAILABILITY_IN_STOCK]);
        $supplier = Supplier::create(['name' => 'Synthetic supplier', 'code' => 'synthetic-link', 'is_active' => true]);
        SupplierProduct::create(['supplier_id' => $supplier->id, 'product_id' => $product->id,
            'supplier_article' => 'SYNTH-THERMEX', 'price_byn' => 100, 'in_stock' => true, 'stock_quantity' => 10,
            'stock_status' => 'in_stock', 'match_status' => 'matched', 'last_synced_at' => now(), 'last_stock_synced_at' => now()]);
        $service = app(ContactCheckoutOffers::class);
        $link = $service->create($lead, $actor, ['product_id' => $product->id, 'quantity' => 1, 'retail_price' => 228, 'approved' => true]);

        return [$actor, $lead, $product, $link, $service];
    }

    private function payload(string $token = 'synthetic-order'): array
    {
        return ['order_token' => $token, 'customer_name' => 'Synthetic buyer', 'customer_phone' => '+375290000012', 'delivery_type' => 'pickup', 'payment_type' => 'cash'];
    }

    public function test_create_link_and_open_native_checkout_do_not_send_or_create_order(): void
    {
        [$actor, $lead, $product, $link, $service] = $this->fixture();
        $url = $service->url($link);
        $this->assertMatchesRegularExpression('~/o/[A-Za-z0-9_-]{22}$~', $url);
        $this->assertNull(parse_url($url, PHP_URL_QUERY));
        $this->assertSame(25, strlen(parse_url($url, PHP_URL_PATH)));
        $this->assertSame(228.0, (float) $link->retail_price);
        $this->get($url)->assertOk()->assertSee('THERMEX dLine U')->assertSee('228.00')
            ->assertSee(route('contact-checkout.store', ['token' => $link->token_encrypted]), false)
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseCount('orders', 0);
        $this->assertNull($lead->fresh()->order_id);
        $this->assertNull($link->fresh()->sms_attempted_at);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_confirmation_uses_approved_price_links_original_lead_and_is_idempotent(): void
    {
        [$actor, $lead, $product, $link, $service] = $this->fixture();
        $this->app['auth']->forgetGuards();
        auth()->logout();
        $url = $service->url($link);
        $this->post($url, $this->payload() + ['price' => 1, 'quantity' => 999, 'product_id' => 999])->assertRedirect($url);
        $this->assertDatabaseCount('orders', 1);
        $order = Order::sole();
        $this->assertSame($order->id, $lead->fresh()->order_id);
        $this->assertSame($order->id, $link->fresh()->order_id);
        $this->assertEquals(228, $order->subtotal);
        $this->assertEquals(228, $order->total);
        $this->assertEquals(228, $order->items()->sole()->price);
        $this->assertEquals(1, $order->items()->sole()->quantity);
        $this->assertEquals($product->id, $order->items()->sole()->product_id);
        $this->assertSame('new', $lead->fresh()->status);
        $this->assertNull($lead->fresh()->responsible_user_id);
        $this->post($url, $this->payload('different-session-token'))->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('Заказ принят')->assertDontSee('Synthetic buyer')->assertDontSee('+375290000012');
        $this->assertDatabaseCount('orders', 1);
        Event::assertDispatchedTimes(NewOrderCreated::class, 1);
    }

    public function test_expired_revoked_and_unavailable_links_cannot_create_orders(): void
    {
        [$actor, $lead, $product, $link, $service] = $this->fixture();
        $link->update(['expires_at' => now()->subSecond()]);
        $this->get($service->url($link))->assertGone();
        $this->post($service->url($link), $this->payload())->assertGone();
        $link->update(['expires_at' => now()->addHour(), 'revoked_at' => now()]);
        $this->post($service->url($link), $this->payload())->assertGone();
        $link->update(['revoked_at' => null]);
        $product->update(['is_active' => false]);
        $this->get($service->url($link))->assertGone();
        $this->post($service->url($link), $this->payload())->assertGone();
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_new_link_revokes_old_and_existing_native_order_stops_confirmation(): void
    {
        [$actor, $lead, $product, $link, $service] = $this->fixture();
        $second = $service->create($lead, $actor, ['product_id' => $product->id, 'quantity' => 1, 'retail_price' => 228, 'approved' => true]);
        $this->assertNotNull($link->fresh()->revoked_at);
        $this->get($service->url($link))->assertGone();
        $existing = Order::withoutEvents(fn () => Order::create(['number' => 'SYNTH-EXISTING', 'customer_name' => 'Synthetic buyer', 'customer_phone' => '+375290000012', 'status' => 'new']));
        $lead->forceFill(['order_id' => $existing->id])->save();
        $this->post($service->url($second), $this->payload())->assertStatus(409);
        $this->assertDatabaseCount('orders', 1);
        $this->assertNull($second->fresh()->order_id);
    }

    public function test_invalid_submission_keeps_offer_available_and_existing_cart_intact(): void
    {
        [$actor, $lead, $product, $link, $service] = $this->fixture();
        $cart = [98765 => ['id' => 98765, 'name' => 'Synthetic postponed item', 'quantity' => 2, 'price' => 50]];
        $this->withSession(['cart' => $cart, 'cart_excluded_ids' => [98765], 'cart_coupon' => 'SYNTH']);
        $this->get($service->url($link))->assertOk();
        $this->assertSame($cart, session('cart'));
        $this->post($service->url($link), ['order_token' => 'invalid'])->assertSessionHasErrors(['customer_name', 'customer_phone']);
        $this->assertSame($cart, session('cart'));
        $this->assertSame('SYNTH', session('cart_coupon'));
        $this->assertNull($link->fresh()->order_id);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_manager_native_action_creates_link_only_and_protects_foreign_card(): void
    {
        [$actor, $lead, $product, $link, $service] = $this->fixture();
        Livewire::test(ViewContactRequest::class, ['record' => $lead->id])
            ->assertActionVisible('prepareCheckoutLink')
            ->callAction('prepareCheckoutLink', data: ['product_id' => $product->id, 'quantity' => 1, 'retail_price' => 228, 'approved' => true])
            ->assertHasNoActionErrors();
        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
        $other = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $lead->update(['responsible_user_id' => $other->id]);
        $this->assertFalse($service->canManage($lead->fresh(), $actor));
        Livewire::test(ViewContactRequest::class, ['record' => $lead->id])->assertActionHidden('prepareCheckoutLink');
    }

    public function test_blocked_form_never_claims_success_or_consumes_link(): void
    {
        [$actor, $lead, $product, $link, $service] = $this->fixture();
        $url = $service->url($link);
        $this->from($url)->post($url, $this->payload() + ['_hpf' => 'robot'])
            ->assertRedirect($url)->assertSessionHas('error')->assertSessionMissing('success');
        $this->assertDatabaseCount('orders', 0);
        $this->assertNull($link->fresh()->order_id);
    }

    public function test_only_explicit_sms_action_sends_and_never_automatically_retries(): void
    {
        [$actor, $lead, $product, $link, $service] = $this->fixture();
        $sms = \Mockery::mock(SmsByClient::class);
        $sms->shouldReceive('configuredForSms')->andReturn(true);
        $sms->shouldReceive('sendSms')->once()->with('+375290000011', 'synthetic-sender', $service->smsText($link))->andReturn('synthetic-sms');
        $this->app->instance(SmsByClient::class, $sms);
        config(['services.sms_by.alphaname_id' => 'synthetic-sender']);
        $service->sendSms($link, $actor);
        $this->assertNotNull($link->fresh()->sms_sent_at);
        $this->assertSame($actor->id, $link->fresh()->sms_requested_by);
        $this->expectException(HttpException::class);
        $service->sendSms($link->fresh(), $actor);
    }
}
