<?php

namespace Tests\Feature;

use App\Jobs\SendOneCOrderReadyToTelegram;
use App\Models\OneCReadyTelegramDelivery;
use App\Models\Order;
use App\Models\User;
use App\Services\Integrations\OneCBridge\OneCOrderReadyTelegram;
use App\Services\Integrations\OneCBridge\OneCOrderStates;
use App\Services\TelegramApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class OneCOrderReadyTelegramTest extends TestCase
{
    use RefreshDatabase;

    private function order(string $delivery = 'courier'): Order
    {
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        config(['services.telegram.bot_token' => 'fake-token', 'services.telegram.orders_chat_id' => '-100TEST',
            'services.telegram.allow_in_tests' => true, 'services.sms_by.enabled' => false]);
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true, 'telegram_username' => 'responsible_test']);
        $order = Order::create(['number' => 'ORD-2026-0250', 'status' => 'processing', 'manager_id' => $manager->id,
            'customer_name' => 'Тест', 'customer_phone' => '+375291234567', 'delivery_type' => $delivery,
            'payment_type' => 'cash', 'payment_status' => 'pending', 'subtotal' => 100, 'total' => 100,
            'onec_order_guid' => 'aaaaaaaa-0000-0000-0000-000000000001', 'onec_order_number' => 'МПУТ-000793']);
        $order->forceFill(['onec_posted' => true, 'onec_deleted' => false, 'onec_doc_status' => 'КОбеспечению'])->save();

        return $order;
    }

    private function ready(Order $order): OneCReadyTelegramDelivery
    {
        app(OneCOrderStates::class)->apply([['Заказ' => $order->onec_order_guid, 'Состояние' => 'ГотовКОтгрузке']]);

        return OneCReadyTelegramDelivery::sole();
    }

    public function test_ready_queues_one_delivery_and_sends_one_mention_with_order_link(): void
    {
        $order = $this->order();
        $delivery = $this->ready($order);
        $notice = $order->manager->notifications()->sole();
        $notice->markAsRead();
        $this->ready($order);
        Queue::assertPushed(SendOneCOrderReadyToTelegram::class, 1);
        Queue::assertPushed(SendOneCOrderReadyToTelegram::class, fn ($job) => $job->afterCommit === true && $job->deliveryId === $delivery->id);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertNotNull($notice->fresh()->read_at);
        $this->mock(TelegramApi::class)->shouldReceive('sendMessage')->once()->withArgs(function ($chat, $text, $options) use ($order): bool {
            $keyboard = json_decode($options['reply_markup'], true);

            return $chat === '-100TEST' && str_contains($text, '@responsible_test')
                && str_contains($text, 'ORD-2026-0250') && str_contains($text, 'МПУТ-000793')
                && ! str_contains($text, '+375') && str_ends_with($keyboard['inline_keyboard'][0][0]['url'], '/admin/orders/'.$order->id)
                && $options['parse_mode'] === 'HTML';
        })->andReturn(['ok' => true, 'result' => ['message_id' => 123]]);
        $job = new SendOneCOrderReadyToTelegram($delivery->id);
        $job->handle(app(OneCOrderReadyTelegram::class));
        $job->handle(app(OneCOrderReadyTelegram::class));
        $this->ready($order);
        $this->assertSame('sent', $delivery->fresh()->status);
        $this->assertSame(123, (int) $delivery->fresh()->message_id);
        $this->assertSame(0, $order->statusSms()->count());
        Queue::assertPushed(SendOneCOrderReadyToTelegram::class, 1);
        Http::assertNothingSent();
    }

    public function test_job_rechecks_responsible_and_does_not_send_to_a_previous_manager(): void
    {
        $order = $this->order();
        $delivery = $this->ready($order);
        $this->mock(TelegramApi::class)->shouldNotReceive('sendMessage');
        $other = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $order->update(['manager_id' => $other->id]);
        app(OneCOrderReadyTelegram::class)->send($delivery->id);
        $this->assertSame('cancelled', $delivery->fresh()->status);
    }

    public function test_explicit_rejection_retries_but_confirmed_delivery_never_repeats(): void
    {
        $order = $this->order();
        $delivery = $this->ready($order);
        $this->mock(TelegramApi::class)->shouldReceive('sendMessage')->twice()
            ->andReturn(['ok' => false, 'error_code' => 429], ['ok' => true, 'result' => ['message_id' => 123]]);
        $sender = app(OneCOrderReadyTelegram::class);
        try {
            $sender->send($delivery->id);
            $this->fail('A rejected send must be retried by the worker.');
        } catch (RuntimeException) {
            $this->assertSame('failed', $delivery->fresh()->status);
        }
        $sender->send($delivery->id);
        $sender->send($delivery->id);
        $this->assertSame('sent', $delivery->fresh()->status);
    }

    public function test_uncertain_reply_does_not_blindly_resend_and_is_visible_in_the_bell(): void
    {
        $order = $this->order();
        $delivery = $this->ready($order);
        $this->mock(TelegramApi::class)->shouldReceive('sendMessage')->once()->andReturn(['ok' => false, 'error' => 'timeout']);
        $sender = app(OneCOrderReadyTelegram::class);
        $sender->send($delivery->id);
        $sender->send($delivery->id);
        $this->ready($order);
        $this->assertSame('unknown', $delivery->fresh()->status);
        $this->assertStringContainsString('Доставка в Telegram не подтверждена', $order->manager->notifications()->sole()->data['body']);
        Queue::assertPushed(SendOneCOrderReadyToTelegram::class, 1);
    }

    public function test_rolled_back_readiness_does_not_leave_an_outbox_event(): void
    {
        $order = $this->order();
        DB::beginTransaction();
        $this->ready($order);
        DB::rollBack();
        $this->assertDatabaseCount('onec_ready_telegram_deliveries', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_pickup_job_can_send_after_the_customer_stage_already_advanced(): void
    {
        $order = $this->order('pickup');
        $delivery = $this->ready($order);
        $this->assertSame('shipped', $order->fresh()->status);
        $this->mock(TelegramApi::class)->shouldReceive('sendMessage')->once()
            ->withArgs(fn ($chat, $text) => str_contains($text, 'Готов к самовывозу.'))->andReturn(['ok' => true]);
        app(OneCOrderReadyTelegram::class)->send($delivery->id);
        $this->assertSame('sent', $delivery->fresh()->status);
    }

    public function test_missing_responsible_only_posts_one_group_message_while_admins_keep_their_bell_notices(): void
    {
        $order = $this->order();
        $order->update(['manager_id' => null]);
        $first = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $second = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $delivery = $this->ready($order);
        $this->assertSame($first->id, $delivery->user_id);
        $this->assertSame(1, $first->notifications()->count());
        $this->assertSame(1, $second->notifications()->count());
        $this->assertDatabaseCount('onec_ready_telegram_deliveries', 1);
        Queue::assertPushed(SendOneCOrderReadyToTelegram::class, 1);
    }

    public function test_readiness_withdrawn_before_send_can_queue_again_when_it_is_confirmed_again(): void
    {
        $order = $this->order();
        $delivery = $this->ready($order);
        $order->forceFill(['onec_state' => 'ОжидаетсяОбеспечение'])->save();
        $this->mock(TelegramApi::class)->shouldReceive('sendMessage')->once()->andReturn(['ok' => true]);
        $sender = app(OneCOrderReadyTelegram::class);
        $sender->send($delivery->id);
        $this->assertSame('cancelled', $delivery->fresh()->status);
        $this->ready($order);
        $sender->send($delivery->id);
        $sender->send($delivery->id);
        $this->assertSame('sent', $delivery->fresh()->status);
        Queue::assertPushed(SendOneCOrderReadyToTelegram::class, 2);
    }

    public function test_interrupted_worker_claim_is_reviewed_without_risking_a_duplicate_send(): void
    {
        $order = $this->order();
        $delivery = $this->ready($order);
        $delivery->update(['status' => 'sending', 'attempted_at' => now()->subMinutes(3)]);
        $this->mock(TelegramApi::class)->shouldNotReceive('sendMessage');
        app(OneCOrderReadyTelegram::class)->send($delivery->id);
        $this->assertSame('unknown', $delivery->fresh()->status);
        $this->assertStringContainsString('Доставка в Telegram не подтверждена', $order->manager->notifications()->sole()->data['body']);
    }
}
