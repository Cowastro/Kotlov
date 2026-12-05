<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Services\ChimneyCalculationRequestService;
use App\Services\TelegramApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TelegramInactiveAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        config(['services.telegram.webhook_secret' => 'test-secret', 'services.sms_by.enabled' => false]);
    }

    public static function deniedCallbacks(): array
    {
        $cases = [];
        foreach (['take_order:', 'take_contact_request:', 'confirm_chimney:'] as $action) {
            foreach (['inactive', 'unknown', 'missing', 'customer', 'ambiguous'] as $identity) {
                $cases[$action.$identity] = [$action, $identity];
            }
        }

        return $cases;
    }

    #[DataProvider('deniedCallbacks')]
    public function test_inactive_or_untrusted_identity_cannot_mutate_from_telegram(string $action, string $identity): void
    {
        if (in_array($identity, ['inactive', 'customer', 'ambiguous'], true)) {
            User::factory()->create(['telegram_username' => 'manager_login',
                'is_active' => $identity !== 'inactive', 'role' => $identity === 'customer' ? 'client' : 'manager']);
        }
        if ($identity === 'ambiguous') {
            User::factory()->create(['telegram_username' => '@MANAGER_LOGIN', 'is_active' => true, 'role' => 'manager']);
        }
        $order = $this->order();
        $before = $order->fresh()->getRawOriginal();
        $this->mock(ChimneyCalculationRequestService::class)->shouldNotReceive('confirm');
        $telegram = Mockery::mock(TelegramApi::class);
        $telegram->shouldReceive('answerCallbackQuery')->once()
            ->with('test-callback', '❌ Ваш Telegram не привязан к активному пользователю CRM.', true)
            ->andReturn(['ok' => true]);
        $this->app->instance(TelegramApi::class, $telegram);

        $this->sendCallback($action.$order->id, $identity === 'missing' ? [] : ['username' => 'manager_login'])
            ->assertOk()->assertJson(['ok' => true]);

        $this->assertSame($before, $order->fresh()->getRawOriginal());
        $this->assertDatabaseCount('orders', 1);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_active_manager_can_still_take_order_with_normalized_username(): void
    {
        $manager = User::factory()->create(['telegram_username' => '@Manager_Login', 'is_active' => true, 'role' => 'manager']);
        $order = $this->order();
        $telegram = Mockery::mock(TelegramApi::class);
        $telegram->shouldReceive('answerCallbackQuery')->once()
            ->with('test-callback', '✅ Вы взяли заказ '.$order->number)->andReturn(['ok' => true]);
        $this->app->instance(TelegramApi::class, $telegram);

        $this->sendCallback('take_order:'.$order->id, ['username' => 'manager_login'])->assertOk();

        $this->assertSame($manager->id, $order->fresh()->manager_id);
        $this->assertSame('checking', $order->fresh()->status);
    }

    private function order(): Order
    {
        return Order::create(['number' => 'TEST-ACCESS-1', 'status' => 'new',
            'customer_name' => 'Тест', 'customer_phone' => '+375290000000',
            'delivery_type' => 'pickup', 'payment_type' => 'cash', 'payment_status' => 'pending',
            'subtotal' => 100, 'total' => 100]);
    }

    private function sendCallback(string $data, array $from): TestResponse
    {
        return $this->postJson('/telegram/webhook', ['callback_query' => [
            'id' => 'test-callback', 'data' => $data, 'from' => $from,
        ]], ['X-Telegram-Bot-Api-Secret-Token' => 'test-secret']);
    }
}
