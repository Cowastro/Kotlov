<?php

namespace Tests\Feature;

use App\Filament\Pages\FinshopSettings;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\FinshopOrderSync;
use App\Services\Orders\FinshopPortal;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class FinshopOrderSyncTest extends TestCase
{
    use RefreshDatabase;

    private const NUMBER = '610-2611-000099';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    public function test_status_sync_does_not_create_an_application_or_mark_order_paid(): void
    {
        $status = 'Новая';
        Http::fake([
            'shop.finshop.by/services/external/shop/v1/auth/login' => Http::response(['sessionToken' => 'demo-session']),
            'shop.finshop.by/services/external/shop/v1/order/find' => function (Request $request) use (&$status) {
                $this->assertTrue($request->hasHeader('session_token', 'demo-session'));
                $this->assertSame(self::NUMBER, $request['ApplicationNumber']);

                return Http::response(['order' => [
                    'applicationNumber' => self::NUMBER, 'statusText' => $status, 'totalPrice' => 2946.30,
                    'clientPhone' => '375290000000',
                ]]);
            },
        ]);
        app(FinshopPortal::class)->save('demo-login', 'test-password', true);
        $this->assertStringNotContainsString('test-password', Storage::disk('local')->get('integrations/finshop/connection.enc'));
        $order = $this->order();
        $sync = app(FinshopOrderSync::class);
        $this->assertSame('Новая', $sync->refresh($order, self::NUMBER)->status);
        $sync->refresh($order, self::NUMBER);
        $status = 'Обработана';
        $this->travel(16)->minutes();
        $this->artisan('finshop:sync-applications')->assertSuccessful();

        $this->assertSame('Обработана', $order->finshopApplication()->firstOrFail()->status);
        $this->assertSame(2, $order->statusHistory()->where('comment', 'like', 'Finshop №%')->count());
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame('checking', $order->fresh()->status);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/order/create'));
    }

    public function test_mismatched_application_stays_unlinked(): void
    {
        Http::fake([
            '*/auth/login' => Http::response(['sessionToken' => 'demo-session']),
            '*/order/find' => Http::response(['order' => [
                'applicationNumber' => self::NUMBER, 'statusText' => 'Новая', 'totalPrice' => 2946.30,
                'clientPhone' => '375291111111',
            ]]),
        ]);
        app(FinshopPortal::class)->save('demo-login', 'test-password', true);
        $order = $this->order();
        $this->expectExceptionMessage('Телефон в заявке Finshop отличается');
        $this->expectException(DomainException::class);
        try {
            app(FinshopOrderSync::class)->refresh($order, self::NUMBER);
        } finally {
            $this->assertDatabaseCount('finshop_applications', 0);
        }
    }

    public function test_order_shows_finshop_and_settings_are_admin_only(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        Livewire::test(ViewOrder::class, ['record' => $this->order()->id])
            ->assertSee('Рассрочка Finshop')->assertSee('Заявка не привязана');
        $this->get(FinshopSettings::getUrl())->assertOk();
        Livewire::test(FinshopSettings::class)
            ->callAction('configureFinshop', ['finshop_login' => 'demo-login', 'finshop_password' => 'demo-secret', 'enabled' => false])
            ->assertHasNoActionErrors();
        Livewire::test(FinshopSettings::class)->mountAction('configureFinshop')
            ->assertSchemaStateSet(['finshop_login' => 'demo-login', 'finshop_password' => null]);

        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]));
        $this->get(FinshopSettings::getUrl())->assertForbidden();
        Http::assertNothingSent();
    }

    private function order(): Order
    {
        return Order::query()->create([
            'number' => 'ORD-FINSHOP-TEST',
            'status' => 'checking',
            'customer_name' => 'Тестовый клиент',
            'customer_phone' => '+375290000000',
            'delivery_type' => 'pickup',
            'payment_type' => 'installment_6',
            'payment_status' => 'pending',
            'subtotal' => 2946.30,
            'total' => 2946.30,
        ]);
    }
}
