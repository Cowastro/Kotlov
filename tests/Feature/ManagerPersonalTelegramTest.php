<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\EditProfile;
use App\Jobs\SendOneCOrderReadyToTelegram;
use App\Models\ManagerTelegramLink;
use App\Models\OneCReadyTelegramDelivery;
use App\Models\Order;
use App\Models\User;
use App\Services\Integrations\OneCBridge\OneCOrderReadyTelegram;
use App\Services\Integrations\OneCBridge\OneCOrderStates;
use App\Services\ManagerTelegramLinking;
use App\Services\TelegramApi;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ManagerPersonalTelegramTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['services.telegram.bot_token' => 'fake-token', 'services.telegram.bot_username' => 'KotlovTestBot',
            'services.telegram.webhook_secret' => 'test-webhook-secret', 'services.telegram.orders_chat_id' => '-100TEST',
            'services.telegram.allow_in_tests' => true, 'services.sms_by.enabled' => false]);
    }

    private function manager(): User
    {
        return User::factory()->create(['role' => 'manager', 'is_active' => true, 'telegram_username' => 'work_nickname']);
    }

    private function message(string $url, string $chat = '123456789'): array
    {
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        return ['text' => '/start '.$query['start'], 'chat' => ['type' => 'private', 'id' => $chat],
            'from' => ['id' => $chat, 'is_bot' => false, 'username' => 'personal_nickname']];
    }

    private function link(User $user, string $chat = '123456789'): void
    {
        $service = app(ManagerTelegramLinking::class);
        $this->assertTrue($service->receive($this->message($service->start($user), $chat)));
        $service->confirm($user);
    }

    private function order(User $manager, string $delivery = 'courier'): Order
    {
        $order = Order::create(['number' => 'ORD-2026-0250', 'status' => 'processing', 'manager_id' => $manager->id,
            'customer_name' => 'Тест', 'customer_phone' => '+375291234567', 'delivery_type' => $delivery,
            'payment_type' => 'cash', 'payment_status' => 'pending', 'subtotal' => 755.84, 'total' => 755.84,
            'onec_order_guid' => 'aaaaaaaa-0000-0000-0000-000000000001', 'onec_order_number' => 'МПУТ-000793']);
        $order->forceFill(['onec_posted' => true, 'onec_deleted' => false, 'onec_doc_status' => 'КОбеспечению'])->save();

        return $order;
    }

    private function ready(Order $order): void
    {
        app(OneCOrderStates::class)->apply([['Заказ' => $order->onec_order_guid, 'Состояние' => 'ГотовКОтгрузке']]);
    }

    public function test_private_chat_is_linked_only_after_trusted_telegram_and_own_profile_confirmation(): void
    {
        $user = $this->manager();
        $service = app(ManagerTelegramLinking::class);
        $url = $service->start($user);
        $message = $this->message($url);
        $this->assertStringNotContainsString(substr($message['text'], 10), ManagerTelegramLink::sole()->token_hash);
        $this->mock(TelegramApi::class)->shouldReceive('sendMessage')->once()->withArgs(fn ($chat, $text) => $chat === '123456789' && str_contains($text, 'Подтвердите привязку'))
            ->andReturn(['ok' => true]);
        $this->postJson('/telegram/webhook', ['message' => $message])->assertForbidden();
        $this->assertNull(ManagerTelegramLink::sole()->candidate_chat_id);
        $headers = ['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'];
        $this->postJson('/telegram/webhook', ['message' => $message], $headers)->assertOk();
        $this->postJson('/telegram/webhook', ['message' => $message], $headers)->assertOk();
        $this->assertFalse($user->fresh()->hasPersonalTelegram());
        $service->confirm($user);
        $this->assertTrue($user->fresh()->hasPersonalTelegram());
        $this->assertSame('123456789', $user->fresh()->telegram_private_chat_id);
        $this->assertSame('work_nickname', $user->fresh()->telegram_username);
        $this->assertSame('personal_nickname', $user->fresh()->telegram_private_username);
        $this->assertDatabaseCount('manager_telegram_links', 0);
        $this->assertFalse($service->receive($message));
        $this->assertArrayNotHasKey('telegram_private_chat_id', $user->fresh()->toArray());
        Http::assertNothingSent();
    }

    public function test_expired_rotated_and_group_tokens_cannot_bind(): void
    {
        $user = $this->manager();
        $service = app(ManagerTelegramLinking::class);
        $old = $this->message($service->start($user));
        $new = $this->message($service->start($user));
        $this->assertFalse($service->receive($old));
        $group = $new;
        $group['chat']['type'] = 'supergroup';
        $this->assertFalse($service->receive($group));
        $mismatch = $new;
        $mismatch['from']['id'] = '999999999';
        $this->assertFalse($service->receive($mismatch));
        $this->travel(11)->minutes();
        $this->assertFalse($service->receive($new));
        $this->expectException(ValidationException::class);
        $service->confirm($user);
    }

    public function test_one_telegram_cannot_be_claimed_by_another_manager_and_unlink_revokes_it(): void
    {
        $first = $this->manager();
        $second = $this->manager();
        $service = app(ManagerTelegramLinking::class);
        $this->link($first);
        $service->receive($this->message($service->start($second)));
        try {
            $service->confirm($second);
            $this->fail('A private Telegram must have one CRM owner.');
        } catch (ValidationException) {
            $this->assertFalse($second->fresh()->hasPersonalTelegram());
        }
        $service->disconnect($first);
        $this->assertFalse($first->fresh()->hasPersonalTelegram());
        $service->confirm($second);
        $this->assertTrue($second->fresh()->hasPersonalTelegram());
    }

    public function test_clients_cannot_create_links_and_untrusted_fields_are_not_mass_assignable(): void
    {
        $this->assertNotContains('telegram_private_chat_id', (new User)->getFillable());
        $this->expectException(HttpException::class);
        app(ManagerTelegramLinking::class)->start(User::factory()->create(['role' => 'client', 'is_active' => true]));
    }

    public function test_own_profile_can_connect_confirm_and_disconnect_without_saving_other_profile_fields(): void
    {
        $user = $this->manager();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $page = Livewire::actingAs($user)->test(EditProfile::class)->assertSee('Личный Telegram')
            ->call('startTelegramLink')->assertHasNoErrors();
        $url = $page->get('telegramStartUrl');
        $this->assertTrue(app(ManagerTelegramLinking::class)->receive($this->message($url)));
        $page->call('$refresh')->assertSee('Подтвердить привязку')
            ->call('confirmTelegramLink')->assertHasNoErrors()->assertSee('personal_nickname');
        $this->assertTrue($user->fresh()->hasPersonalTelegram());
        $page->call('disconnectTelegram')->assertHasNoErrors();
        $this->assertFalse($user->fresh()->hasPersonalTelegram());
    }

    public function test_ord_0250_gets_one_group_and_one_private_message_without_sms(): void
    {
        $user = $this->manager();
        $this->link($user);
        $order = $this->order($user);
        $this->ready($order);
        $this->ready($order);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('onec_ready_telegram_deliveries', 2);
        Queue::assertPushed(SendOneCOrderReadyToTelegram::class, 2);
        $this->mock(TelegramApi::class)->shouldReceive('sendMessage')->once()->withArgs(fn ($chat, $text) => $chat === '-100TEST' && str_contains($text, '@work_nickname'))->andReturn(['ok' => true]);
        app(TelegramApi::class)->shouldReceive('sendMessage')->once()->withArgs(fn ($chat, $text) => $chat === '123456789' && str_contains($text, 'ORD-2026-0250') && str_contains($text, 'МПУТ-000793'))->andReturn(['ok' => true]);
        $sender = app(OneCOrderReadyTelegram::class);
        foreach (OneCReadyTelegramDelivery::all() as $delivery) {
            $sender->send($delivery->id);
            $sender->send($delivery->id);
        }
        $this->ready($order);
        $this->assertSame(2, OneCReadyTelegramDelivery::where('status', 'sent')->count());
        Queue::assertPushed(SendOneCOrderReadyToTelegram::class, 2);
        $this->assertSame(0, $order->statusSms()->count());
        $this->assertSame('processing', $order->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_disconnecting_before_private_send_cancels_the_old_destination(): void
    {
        $user = $this->manager();
        $this->link($user);
        $order = $this->order($user);
        $this->ready($order);
        $private = OneCReadyTelegramDelivery::where('channel', 'private')->sole();
        app(ManagerTelegramLinking::class)->disconnect($user);
        $this->mock(TelegramApi::class)->shouldNotReceive('sendMessage');
        app(OneCOrderReadyTelegram::class)->send($private->id);
        $this->assertSame('cancelled', $private->fresh()->status);
    }

    public function test_linking_after_pickup_became_ready_adds_only_the_personal_channel(): void
    {
        $user = $this->manager();
        $order = $this->order($user, 'pickup');
        $this->ready($order);
        $this->assertSame('shipped', $order->fresh()->status);
        $this->assertDatabaseCount('onec_ready_telegram_deliveries', 1);
        $this->link($user);
        $this->ready($order);
        $this->assertDatabaseCount('onec_ready_telegram_deliveries', 2);
        $this->assertDatabaseCount('notifications', 1);
        Queue::assertPushed(SendOneCOrderReadyToTelegram::class, 2);
    }

    public function test_private_channel_does_not_depend_on_group_configuration(): void
    {
        $user = $this->manager();
        $this->link($user);
        config(['services.telegram.orders_chat_id' => null]);
        $order = $this->order($user);
        $this->ready($order);
        $this->assertSame('private', OneCReadyTelegramDelivery::sole()->channel);
        $this->mock(TelegramApi::class)->shouldReceive('sendMessage')->once()->withArgs(fn ($chat) => $chat === '123456789')->andReturn(['ok' => true]);
        app(OneCOrderReadyTelegram::class)->send(OneCReadyTelegramDelivery::sole()->id);
        $this->assertSame('sent', OneCReadyTelegramDelivery::sole()->status);
    }

    public function test_configured_secret_also_protects_existing_bot_callbacks(): void
    {
        $this->mock(TelegramApi::class)->shouldNotReceive('sendMessage');
        $update = ['callback_query' => ['id' => 'fake', 'data' => 'unknown', 'from' => ['id' => 123456789]]];
        $this->postJson('/telegram/webhook', $update)->assertForbidden();
        $this->postJson('/telegram/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'wrong'])->assertForbidden();
        $this->postJson('/telegram/webhook', $update, ['X-Telegram-Bot-Api-Secret-Token' => 'test-webhook-secret'])->assertOk();
    }

    public function test_disabled_manager_cannot_finish_linking_and_regeneration_is_limited(): void
    {
        $user = $this->manager();
        $service = app(ManagerTelegramLinking::class);
        $this->link($user);
        $service->disconnect($user);
        $service->start($user);
        $message = $this->message($service->start($user));
        $this->assertTrue($service->receive($message));
        try {
            $service->start($user);
            $this->fail('Repeated link generation must be rate limited.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('manager_telegram_links', 1);
        }
        $user->forceFill(['is_active' => false])->save();
        $this->expectException(HttpException::class);
        $service->confirm($user);
    }
}
