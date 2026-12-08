<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\OneCOrderProfile;
use App\Models\Order;
use App\Models\User;
use App\Services\Orders\CustomerReturnAccess;
use App\Services\SmsByClient;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class CustomerOrderReturnTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api-kassa.evropochta.by/api/external/';

    private const TRACK = 'BY000000000022';

    public function test_customer_to_manager_return_workflow_keeps_the_outgoing_shipment_and_payment_intact(): void
    {
        Storage::fake('local');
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
        $otherManager = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $order->update(['manager_id' => $manager->id]);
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
        $notification = $manager->unreadNotifications()->sole();
        $this->assertSame('Новая заявка на возврат · '.$order->number, $notification->data['title']);
        $this->assertStringEndsWith('/admin/orders/'.$order->id.'#order-customer-return', $notification->data['actions'][0]['url']);
        $this->assertFalse($otherManager->notifications()->exists());
        $this->assertFalse($customer->notifications()->exists());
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
            ['receipt_confirmed' => true, 'receipt_notes' => 'Комплект полный, без следов использования. Возврат одной позиции по цене заказа.', 'receipt_refund_amount' => 75])->assertHasNoActionErrors();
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

    public function test_return_notifies_active_admin_when_responsible_manager_is_inactive(): void
    {
        [$order, $customer] = $this->makeOrder();
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => false]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $order->update(['manager_id' => $manager->id]);

        $this->actingAs($customer)->post(route('account.orders.returns.store', $order), [
            'reason' => 'Покупатель оформил возврат',
            'quantities' => [$order->items()->value('id') => 1],
        ])->assertRedirect();

        $this->assertFalse($manager->notifications()->exists());
        $this->assertSame('Новая заявка на возврат · '.$order->number, $admin->unreadNotifications()->sole()->data['title']);
    }

    public function test_order_without_email_uses_sms_and_keeps_bank_details_encrypted(): void
    {
        config(['services.sms_by.enabled' => true, 'services.evropochta.token' => null]);
        $this->mock(SmsByClient::class, function ($mock): void {
            $mock->shouldReceive('configuredForSms')->andReturn(false);
            $mock->shouldReceive('sendVerificationCode')->once()->with('375291234567')
                ->andReturn(['code' => '347568', 'sms_id' => 'sms-test']);
        });
        [$order, $customer] = $this->makeOrder();
        $order->update(['customer_email' => null, 'user_id' => null]);
        $unverifiedOrder = $order->replicate();
        $unverifiedOrder->forceFill(['number' => 'TEST-OTHER-GUEST', 'evropochta_tracking_number' => self::TRACK])->save();
        $this->actingAs($customer);
        $start = [
            'order_number' => $order->number, 'tracking_number' => $order->evropochta_tracking_number,
            'access_method' => 'phone', 'phone' => '8 (029) 123-45-67',
        ];
        $this->get(route('customer-returns.index'))->assertOk()->assertSeeText('Условия возврата');
        $this->get(route('customer-returns.guest', $order))->assertForbidden();
        $this->post(route('customer-returns.send-access'), $start)->assertSessionHas('return_sms_sent');
        $this->post(route('customer-returns.confirm-phone'), ['phone_code' => '000000'])->assertSessionHasErrors('phone_code');
        $verified = $this->post(route('customer-returns.confirm-phone'), ['phone_code' => '347568']);
        $verified->assertRedirect();
        $link = $verified->headers->get('Location');
        $this->assertNotNull($customer->fresh()->phone_verified_at);
        $this->assertSame('375291234567', $customer->fresh()->phone);
        $this->get($link)->assertOk()->assertSeeText('IBAN белорусского счёта');

        $iban = 'BY13NBRB3600900000002Z00AB00';
        $data = [
            'reason' => 'Просьба о возврате', 'quantities' => [$order->items()->value('id') => 1],
            'refund_holder' => 'Иван Иванов', 'refund_iban' => $iban,
        ];
        $this->post($link, array_replace($data, ['refund_iban' => 'BY00NBRB3600900000002Z00AB00']))
            ->assertSessionHasErrors('refund_iban')->assertSessionMissing('_old_input.refund_iban');
        $this->post($link, $data)->assertRedirect();
        $return = $order->customerReturns()->sole();
        $this->assertSame($iban, $return->refund_bank_details['iban']);
        $this->assertStringNotContainsString($iban, $return->getRawOriginal('refund_bank_details'));
        $this->get($link)->assertOk()->assertSeeText('Заявка на возврат принята')->assertDontSeeText($iban);
        $this->get(route('account'))->assertOk()->assertSeeText('Добавлены в кабинет TEST-CUSTOMER-RETURN')
            ->assertDontSeeText('TEST-OTHER-GUEST');
        $this->assertSame($customer->id, $order->fresh()->user_id);
        $this->assertNull($unverifiedOrder->fresh()->user_id);
        $this->flushSession();
        $this->get($link)->assertNotFound();
    }

    public function test_email_access_is_sent_only_for_matching_order_and_track(): void
    {
        config(['services.evropochta.token' => null]);
        [$order] = $this->makeOrder();
        $order->update(['customer_email' => 'return@example.test']);
        $link = null;
        Mail::shouldReceive('raw')->once()->withArgs(function (string $body, callable $configure) use (&$link): bool {
            preg_match('~https?://\S+~', $body, $matches);
            $link = $matches[0] ?? null;
            $message = new Message(new Email);
            $configure($message);

            return $message->getSymfonyMessage()->getTo()[0]->getAddress() === 'return@example.test';
        });
        $access = ['order_number' => $order->number, 'tracking_number' => self::TRACK, 'access_method' => 'email'];
        $this->post(route('customer-returns.send-access'), $access)->assertSessionHas('return_access_sent');
        $this->assertNull($link);
        $access['tracking_number'] = $order->evropochta_tracking_number;
        $this->post(route('customer-returns.send-access'), $access)->assertSessionHas('return_access_sent');
        $this->assertNotNull($link);
        $this->get($link)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertSeeText('Отправить заявку');
        $order->update(['customer_email' => 'changed@example.test']);
        $this->get($link)->assertNotFound();
    }

    public function test_manager_can_copy_or_send_return_link_without_creating_a_shipment(): void
    {
        config(['app.url' => 'https://kotlov.by', 'services.evropochta.token' => null, 'services.sms_by.alphaname_id' => 'test-sender']);
        [$order] = $this->makeOrder();
        $order->update(['customer_email' => null]);
        $smsText = null;
        $this->mock(SmsByClient::class, function ($mock) use (&$smsText): void {
            $mock->shouldReceive('configuredForSms')->andReturn(true);
            $mock->shouldReceive('sendSms')->once()->with('375291234567', 'test-sender', \Mockery::on(function ($text) use (&$smsText): bool {
                $smsText = $text;

                return mb_strlen($text, 'UTF-8') <= 70 && str_contains($text, 'https://kotlov.by/v/');
            }))->andReturn('return-sms-test');
        });
        $manager = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $page = Livewire::actingAs($manager)->test(ViewOrder::class, ['record' => $order->id])
            ->assertSee('Ссылка на возврат')->assertSee('Отправить ссылку по СМС');
        $copyAction = TestAction::make('shareCustomerReturnLink')->schemaComponent('customerReturnActions', 'infolist');
        $page->mountAction($copyAction)->assertActionMounted($copyAction);
        $this->assertStringContainsString('Ссылка на форму возврата', $page->instance()->getMountedAction()->getModalContent()->render());
        $this->assertNull($smsText);
        $page->call('unmountAction')
            ->callAction(TestAction::make('sendCustomerReturnSms')->schemaComponent('customerReturnActions', 'infolist'))
            ->assertHasNoActionErrors();
        $this->assertDatabaseHas('order_status_sms', [
            'order_id' => $order->id, 'order_status' => 'customer_return', 'sms_id' => 'return-sms-test', 'state' => 'accepted',
        ]);
        $this->assertNotNull($smsText);
        $this->assertFalse($order->customerReturns()->exists());
        auth()->logout();
        $short = substr($smsText, strlen('KOTLOV: Возврат '));
        $long = $this->get($short)->assertRedirect()->headers->get('Location');
        $this->get($long)->assertOk()->assertSeeText('Отправить заявку');
        $copy = app(CustomerReturnAccess::class)->managerLink($order);
        $this->get($copy)->assertOk()->assertSeeText('Реквизиты для перевода на счёт');
        $this->travel(25)->hours();
        $this->get($short)->assertNotFound();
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
        $profile = OneCOrderProfile::query()->create([
            'name' => 'Тестовая розница', 'document' => 'customer', 'customer_mode' => 'retail',
            'header' => ['Организация_Key' => '6e310ed3-97e4-11e9-b722-1c1b0d1de7c2'],
        ]);
        $order->forceFill(['evropochta_tracking_number' => 'BY000000000011', 'onec_profile_id' => $profile->id])->save();
        $order->items()->create(['product_name' => 'Датчик', 'price' => 75, 'quantity' => 2, 'total' => 150]);

        return [$order, $customer];
    }
}
