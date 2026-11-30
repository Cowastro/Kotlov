<?php

namespace Tests\Feature;

use App\Filament\Pages\FinshopSettings;
use App\Filament\Resources\FinshopOrders\Pages\ListFinshopOrders;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Order;
use App\Models\OrderItem;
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

        $status = 'Утверждена';
        $this->travel(16)->minutes();
        $this->artisan('finshop:sync-applications')->assertSuccessful();
        $this->assertSame('Утверждена', $order->finshopApplication()->firstOrFail()->status);

        $requests = Http::recorded()->count();
        $this->travel(16)->minutes();
        $this->artisan('finshop:sync-applications')->assertSuccessful();
        $sync->refresh($order, self::NUMBER, background: true);
        Http::assertSentCount($requests);

        $status = 'Подписана';
        $this->assertSame('Подписана', $sync->refresh($order, self::NUMBER)->status);
        $this->assertSame('pending', $order->fresh()->payment_status);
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

    #[\PHPUnit\Framework\Attributes\TestWith([null], 'Finshop confirms submission')]
    #[\PHPUnit\Framework\Attributes\TestWith(['manual'], 'Manager recovers after a missing response')]
    #[\PHPUnit\Framework\Attributes\TestWith(['background'], 'Scheduler recovers after a missing response')]
    public function test_submission_from_order_links_the_application_without_a_duplicate(?string $recovery): void
    {
        $remote = null;
        $ok = ['errorInfo' => ['error' => '0']];
        Http::fake([
            '*/auth/login' => Http::response(['sessionToken' => 'demo-session']),
            '*/util/categories' => Http::response($ok + ['categories' => [['id' => 1135, 'name' => 'Отопительный котел']]]),
            '*/util/settings/get' => Http::response($ok + ['questions' => [
                ['id' => 'SHOP_SETTING_PRODUCT_TYPE', 'value' => '1;2;3'],
            ]]),
            '*/util/uniqId' => Http::response($ok + ['id' => self::NUMBER]),
            '*/setting/info' => Http::response($ok + ['shopName' => 'KOTLOV']),
            '*/draft/create' => function (Request $request) use (&$remote, $ok) {
                $this->assertSame(['1'], $request['PartnerProductTypes']);
                $this->assertSame('1135', $request['ProductOrder'][0]['Template']);
                $this->assertSame(6.30, (float) $request['ShippingPrice']);
                $this->assertSame(2940.00, (float) $request['TotalPrice']);
                $remote = [
                    'applicationNumber' => $request['ApplicationNumber'], 'statusText' => 'Черновик', 'status' => 0,
                    'totalPrice' => $request['TotalPrice'], 'shippingPrice' => $request['ShippingPrice'],
                    'clientPhone' => $request['PhoneContact'], 'externalShopOrderId' => 'finshop-draft-1',
                ];

                return Http::response($ok);
            },
            '*/order/find' => function () use (&$remote, $ok) {
                return Http::response($ok + ['order' => $remote]);
            },
            '*/order/create' => function (Request $request) use (&$remote, $ok, $recovery) {
                $this->assertSame(self::NUMBER, $request['ApplicationNumber']);
                $this->assertSame('finshop-draft-1', $request['DraftId']);
                $remote['status'] = 1;
                $remote['statusText'] = 'Новая';

                return $recovery === null ? Http::response($ok) : Http::response([], 503);
            },
        ]);
        app(FinshopPortal::class)->save('demo-login', 'test-password', true);
        $order = $this->order();
        $order->update(['delivery_price' => 6.30, 'subtotal' => 2940]);
        OrderItem::create([
            'order_id' => $order->id, 'product_name' => 'Тестовый котёл', 'price' => 1470, 'quantity' => 2, 'total' => 2940,
            'fulfillment_confirmed_at' => now(), 'fulfillment_availability_status' => 'available',
        ]);
        $order->refresh()->load('items');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]));
        $page = Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->assertActionVisible('createFinshopApplication')
            ->mountAction('createFinshopApplication')
            ->assertSchemaStateSet(['name' => $order->customer_name, 'expiry' => 7]);
        $form = $page->get('mountedActions.0.data');
        $key = array_key_first($form['items']);
        $form['items'][$key] = array_replace($form['items'][$key], ['category' => 1135, 'origin' => 'other', 'vat' => 20, 'days' => 5]);
        $page->fillForm($form)->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(self::NUMBER, $order->fresh()->finshop_submission_number);
        if ($recovery !== null) {
            $page->assertNotified('Finshop не подтвердил операцию. Проверьте данные заявки перед повтором.');
            $this->assertDatabaseCount('finshop_applications', 0);
            if ($recovery === 'manual') {
                Livewire::test(ViewOrder::class, ['record' => $order->id])
                    ->assertSee('Проверить отправку Finshop')
                    ->callAction('manageFinshopApplication')->assertHasNoActionErrors();
            } else {
                $this->travel(3)->minutes();
                $this->artisan('finshop:sync-applications')->assertSuccessful();
            }
        }
        $this->assertSame('2946.30', $order->finshopApplication()->firstOrFail()->amount);
        $this->assertSame('Новая', $order->finshopApplication()->firstOrFail()->status);
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame(1, $order->statusHistory()->where('comment', 'Finshop №'.self::NUMBER.' · Новая')->count());
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/order/create')));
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

    public function test_installment_queue_prioritizes_goods_checks_and_keeps_normal_wait_out_of_attention(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]));

        $needsCheck = $this->order();
        OrderItem::create([
            'order_id' => $needsCheck->id, 'product_name' => 'Котёл',
            'price' => 2946.30, 'quantity' => 1, 'total' => 2946.30,
        ]);
        $waiting = $needsCheck->replicate();
        $waiting->number = 'ORD-FINSHOP-WAIT';
        $waiting->save();
        $cash = $needsCheck->replicate();
        $cash->number = 'ORD-CASH-TEST';
        $cash->payment_type = 'cash';
        $cash->save();
        foreach ([$needsCheck, $waiting] as $order) {
            $order->finshopApplication()->create([
                'number' => '610-2611-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT),
                'status' => 'Новая', 'amount' => 2946.30, 'checked_at' => now(), 'attempted_at' => now(),
            ]);
        }

        Livewire::test(ListOrders::class)
            ->assertSee('Рассрочка · Новая')->assertSee('Проверить товар');
        Livewire::test(ViewOrder::class, ['record' => $needsCheck->id])->assertSee('Рассрочка · Finshop · Новая');
        Livewire::test(ListFinshopOrders::class)
            ->assertCanSeeTableRecords([$needsCheck, $waiting])
            ->assertCanNotSeeTableRecords([$cash])
            ->assertSee('Ждём результат Finshop')
            ->set('activeTab', 'attention')
            ->assertCanSeeTableRecords([$needsCheck])
            ->assertCanNotSeeTableRecords([$waiting]);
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
