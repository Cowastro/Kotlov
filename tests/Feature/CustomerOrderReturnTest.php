<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Order;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class CustomerOrderReturnTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api-kassa.evropochta.by/api/external/';

    private const TRACK = 'BY000000000022';

    public function test_customer_to_manager_return_workflow_keeps_the_outgoing_shipment_and_payment_intact(): void
    {
        config(['services.evropochta.token' => 'fake-token', 'services.evropochta.checkout_origin' => 612]);
        Http::preventStrayRequests();
        Http::fake([
            self::API.'stores' => Http::response([
                ['id' => 396, 'city' => 'Узда', 'type' => 1, 'ops_name' => 'Отделение', 'ops_number' => 396],
                ['id' => 612, 'city' => 'Минск', 'type' => 1, 'ops_name' => 'Отделение', 'ops_number' => 612],
            ]),
            self::API.'postal/create' => Http::response(['number' => self::TRACK]),
            self::API.'label/address/'.self::TRACK => Http::response('%PDF-1.7 data', 200, ['Content-Type' => 'application/pdf']),
        ]);
        [$order, $customer] = $this->makeOrder();
        $other = User::factory()->create();
        $manager = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $id = $order->items()->value('id');
        $url = route('account.orders.show', $order);
        $submit = route('account.orders.returns.store', $order);
        $payload = ['reason' => 'Не подошла комплектация', 'branch_id' => 396, 'quantities' => [$id => 1]];

        $this->actingAs($other)->post($submit, $payload)->assertNotFound();
        $this->actingAs($customer)->get($url)->assertOk()->assertSeeText('Вернуть товар');
        $this->get($url.'?return=1')->assertOk()->assertSeeText('Узда, №396')->assertDontSeeText('Минск, №612');
        $this->post($submit, $payload)->assertRedirect($url.'#order-return');
        $this->post($submit, $payload)->assertSessionHasErrors('return_request');
        $return = $order->customerReturns()->sole();
        $this->get($url)->assertOk()->assertSeeText('Заявка на возврат принята');
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $page = Livewire::actingAs($manager)->test(ViewOrder::class, ['record' => $order->id]);
        $page->assertSee('Не подошла комплектация')->assertSee('Оформить обратную посылку')
            ->callAction(TestAction::make('createReturnLabel')->schemaComponent('customerReturnActions', 'infolist'), [
                'branch_id' => 396, 'shipment_payer' => 1, 'sender_name' => 'Иван', 'sender_surname' => 'Иванов',
                'sender_phone' => '+375291234567', 'sender_address' => 'Узда, улица Тестовая, 1', 'sender_house' => '1',
                'receiver_name' => 'Пётр', 'receiver_surname' => 'Петров', 'receiver_phone_number' => '+375291234568',
                'weight' => 2, 'length' => 25, 'width' => 20, 'height' => 15,
            ])->assertHasNoActionErrors();
        $this->assertSame(self::TRACK, $return->fresh()->tracking_number);
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'postal/create'
            && $request['external_id'] === 'KOTLOV-RETURN-'.$return->id
            && $request['store_id_start'] === 396 && $request['store_id_finish'] === 612
            && $request['is_juristic'] === false && $request['payment_amount'] === 0
            && $request['shipment_payer'] === 1 && $request['sender']['address']['house_number'] === '1');

        $label = route('account.orders.returns.label', [$order, $return]);
        $this->actingAs($other)->get($label)->assertNotFound();
        $this->actingAs($customer)->get($url)->assertOk()->assertSeeText(self::TRACK)->assertSeeText('Доставку оплачивает магазин');
        $this->get($label)->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $page = Livewire::actingAs($manager)->test(ViewOrder::class, ['record' => $order->id]);
        $page->callAction(TestAction::make('markCustomerReturnReceived')->schemaComponent('customerReturnActions', 'infolist'),
            ['receipt_confirmed' => true])->assertHasNoActionErrors();
        $page->callAction(TestAction::make('markCustomerReturnRefunded')->schemaComponent('customerReturnActions', 'infolist'),
            ['refund_confirmed' => true, 'refund_amount' => 75, 'refund_reference' => 'TEST-PAYOUT-1'])
            ->assertHasNoActionErrors();
        $this->actingAs($customer)->get($url)->assertOk()->assertSeeText('Деньги возвращены')->assertSeeText('75,00 BYN')
            ->assertDontSeeText('TEST-PAYOUT-1');
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame('BY000000000011', $order->fresh()->evropochta_tracking_number);
        $this->post($submit, array_replace($payload, ['quantities' => [$id => 2]]))->assertSessionHasErrors('return_request');
        $this->post($submit, $payload)->assertRedirect($url.'#order-return');
        $this->assertSame(2, $order->customerReturns()->count());
    }

    public function test_undelivered_order_cannot_submit_return(): void
    {
        [$order, $customer] = $this->makeOrder('shipped');

        $this->actingAs($customer)->get(route('account.orders.show', $order))->assertOk()->assertDontSeeText('Вернуть товар');
        $this->post(route('account.orders.returns.store', $order), [])->assertNotFound();
    }

    private function makeOrder(string $status = 'delivered'): array
    {
        $customer = User::factory()->create();
        $order = Order::query()->create([
            'user_id' => $customer->id, 'number' => 'TEST-CUSTOMER-RETURN', 'status' => $status,
            'customer_name' => 'Иван Иванов', 'customer_phone' => '+375291234567',
            'delivery_type' => 'evropochta', 'payment_type' => 'evropochta_cod', 'payment_status' => 'paid',
            'subtotal' => 150, 'total' => 158, 'delivery_price' => 8,
        ]);
        $order->forceFill(['evropochta_tracking_number' => 'BY000000000011'])->save();
        $order->items()->create(['product_name' => 'Датчик', 'price' => 75, 'quantity' => 2, 'total' => 150]);

        return [$order, $customer];
    }
}
