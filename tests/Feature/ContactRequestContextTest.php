<?php

namespace Tests\Feature;

use App\Filament\Resources\ContactRequests\Pages\ViewContactRequest;
use App\Livewire\ContactRequestContextPanel;
use App\Livewire\ContactRequestDialog;
use App\Models\ContactRequest;
use App\Models\DealByOrderInbox;
use App\Models\Order;
use App\Models\User;
use App\Services\Crm\ContactRequestContext;
use App\Support\AdminRoleAccess;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class ContactRequestContextTest extends TestCase
{
    use RefreshDatabase;

    private function actor(): User
    {
        $actor = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->actingAs($actor);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $actor;
    }

    private function lead(?string $phone = '+375 (29) 000-00-11', array $extra = []): ContactRequest
    {
        $lead = ContactRequest::create($extra + ['name' => 'Synthetic contact', 'phone' => $phone, 'message' => 'Test', 'source' => 'quick_callback', 'status' => 'new']);
        if (isset($extra['order_id'])) {
            $lead->forceFill(['order_id' => $extra['order_id']])->save();
        }

        return $lead;
    }

    private function order(string $number, string $phone, array $extra = []): Order
    {
        return Order::withoutEvents(function () use ($number, $phone, $extra) {
            $order = Order::create($extra + ['number' => $number, 'customer_phone' => $phone, 'customer_name' => 'Synthetic contact', 'status' => 'new']);
            if (isset($extra['created_at'])) {
                $order->forceFill(['created_at' => $extra['created_at']])->save();
            }

            return $order;
        });
    }

    public function test_same_saved_number_finds_separate_telegram_dialogs_and_historical_orders_without_writes(): void
    {
        $actor = $this->actor();
        $lead = $this->lead();
        $dialog = $this->lead('8 (029) 000-00-11', ['external_source' => 'telegram_bot', 'external_id' => 'synthetic-1', 'status' => 'done']);
        $second = $this->lead('290000011', ['source' => 'telegram_channel']);
        $open = $this->order('SYNTH-OPEN', '+375290000011');
        $closed = $this->order('SYNTH-DELIVERED', '80 29 000 00 11', ['status' => 'delivered', 'manager_id' => $actor->id, 'created_at' => now()->subYear()]);
        $this->lead('+375 (44) 000-00-11', ['external_source' => 'telegram_bot', 'external_id' => 'synthetic-2']);
        $this->order('SYNTH-OTHER', '+375440000011');
        $this->lead(null, ['external_source' => 'telegram_bot', 'external_id' => 'synthetic-3', 'message' => 'phone +375290000011']);
        $before = [ContactRequest::all()->toArray(), Order::all()->toArray()];
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Notification::fake();
        $writes = [];
        DB::listen(function ($event) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|drop|create)\b/i', $event->sql)) {
                $writes[] = $event->sql;
            }
        });
        $result = app(ContactRequestContext::class)->inspect($lead, $actor);
        $this->assertSame('+375290000011', $result['phone']);
        $this->assertEqualsCanonicalizing([$dialog->id, $second->id], array_column($result['dialogs'], 'id'));
        $this->assertEqualsCanonicalizing([$open->id, $closed->id], array_column($result['orders'], 'id'));
        $this->assertSame(now()->subYear()->timezone('Europe/Minsk')->format('d.m.Y H:i'), collect($result['orders'])->firstWhere('id', $closed->id)['date']);
        $this->assertSame($before, [ContactRequest::all()->toArray(), Order::all()->toArray()]);
        $this->assertSame([], $writes);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
    }

    public function test_foreign_owned_or_denied_records_are_not_disclosed(): void
    {
        $actor = $this->actor();
        $other = User::factory()->create(['role' => 'manager']);
        $lead = $this->lead();
        $this->lead('+375290000011', ['source' => 'telegram_channel', 'responsible_user_id' => $other->id]);
        $this->order('SYNTH-HIDDEN', '+375290000011', ['manager_id' => $other->id]);
        $result = app(ContactRequestContext::class)->inspect($lead, $actor);
        $this->assertSame([], $result['dialogs']);
        $this->assertSame([], $result['orders']);
        $denied = $this->lead('+375290000011', ['responsible_user_id' => $other->id]);
        $this->assertNull(app(ContactRequestContext::class)->inspect($denied, $actor)['phone']);
        $actor->update(['is_active' => false]);
        $this->assertNull(app(ContactRequestContext::class)->inspect($lead, $actor)['phone']);
        $client = User::factory()->create(['role' => 'client']);
        $this->actingAs($client);
        $this->assertNull(app(ContactRequestContext::class)->inspect($lead, $client)['phone']);
    }

    public function test_missing_invalid_multiple_or_text_only_phone_does_not_match(): void
    {
        $actor = $this->actor();
        foreach ([null, '', '12345', '+375290000011 / +375290000012', 'Call +375290000011'] as $phone) {
            $result = app(ContactRequestContext::class)->inspect($this->lead($phone), $actor);
            $this->assertNull($result['phone']);
            $this->assertSame([], $result['dialogs']);
            $this->assertSame([], $result['orders']);
        }
    }

    public function test_dialog_and_callback_page_show_phone_and_related_links_through_native_components(): void
    {
        $this->actor();
        $lead = $this->lead();
        $dialog = $this->lead('8 (029) 000-00-11', ['external_source' => 'telegram_bot', 'external_id' => 'synthetic-ui']);
        $this->order('SYNTH-HISTORY', '+375290000011', ['status' => 'cancelled']);
        Livewire::test(ViewContactRequest::class, ['record' => $lead->id])
            ->assertSee('Связанные диалоги')->assertSee('Связанные заказы')->assertSee('SYNTH-HISTORY')->assertSee('Копировать')->assertDontSee('@js(', false)
            ->assertSee('tel:+375290000011', false);
        Livewire::test(ContactRequestDialog::class, ['contactRequestId' => $dialog->id])
            ->assertSee('Связанные заказы')->assertSee('SYNTH-HISTORY')->assertSee('Позвонить')
            ->assertSee('tel:+375290000011', false);
        $this->assertSame('new', $lead->fresh()->status);
        $this->assertNull($lead->fresh()->responsible_user_id);
    }

    public function test_record_level_permission_is_checked_for_each_match(): void
    {
        $actor = $this->actor();
        $lead = $this->lead();
        $hidden = $this->lead('290000011', ['source' => 'telegram_channel']);
        $order = $this->order('SYNTH-DENIED', '+375290000011');
        $gate = new \Illuminate\Auth\Access\Gate(app(), fn () => $actor);
        Gate::swap($gate);
        Gate::before(fn ($user, $ability, $args) => $ability === 'view'
            && (($args[0] ?? null) instanceof ContactRequest && $args[0]->id === $hidden->id
                || ($args[0] ?? null) instanceof Order && $args[0]->id === $order->id) ? false : null);
        Gate::before(fn ($user, $ability, $args) => AdminRoleAccess::authorize($user, $ability, $args));
        // Resource authorization uses the same Gate checks as the target page.
        $result = app(ContactRequestContext::class)->inspect($lead, $actor);
        $this->assertSame([], $result['dialogs']);
        $this->assertSame([], $result['orders']);
    }

    public function test_explicit_order_without_contacts_is_shown_and_email_candidates_are_not_linked(): void
    {
        $actor = $this->actor();
        $linked = $this->order('SYNTH-EXPLICIT', '+375291111111');
        $lead = $this->lead(null, ['order_id' => $linked->id]);
        $result = app(ContactRequestContext::class)->inspect($lead, $actor);
        $this->assertSame([$linked->id], array_column($result['orders'], 'id'));
        $this->assertSame('Привязан к обращению', $result['orders'][0]['basis']);
        Livewire::test(ViewContactRequest::class, ['record' => $lead->id])->assertSee('SYNTH-EXPLICIT');
        $emailOrder = $this->order('SYNTH-EMAIL', '+375292222222', ['customer_email' => 'Buyer@Example.test']);
        $this->order('SYNTH-WRONG-EMAIL', '+375293333333', ['customer_email' => 'buyer+other@example.test']);
        $lead->update(['email' => ' buyer@example.test ']);
        $result = app(ContactRequestContext::class)->inspect($lead->fresh(), $actor);
        $this->assertSame([$linked->id, $emailOrder->id], array_column($result['orders'], 'id'));
        $this->assertSame('Совпадение по email', $result['orders'][1]['basis']);
        $this->assertSame($linked->id, $lead->fresh()->order_id);
    }

    public function test_deal_by_uses_its_own_card_and_explicit_phone_match_is_not_duplicated(): void
    {
        $actor = $this->actor();
        $order = $this->order('DBY-SYNTH', '8 (029) 000-00-11');
        DealByOrderInbox::create(['remote_order_id' => 'synthetic-context', 'order_id' => $order->id,
            'first_seen_at' => now(), 'last_seen_at' => now(), 'payload_hash' => hash('sha256', 'demo'), 'payload' => []]);
        $lead = $this->lead('+375290000011', ['order_id' => $order->id]);
        $result = app(ContactRequestContext::class)->inspect($lead, $actor);
        $this->assertCount(1, $result['orders']);
        $this->assertStringContainsString('/admin/deal-by-orders/'.$order->id, $result['orders'][0]['url']);
        $this->assertSame('Привязан к обращению', $result['orders'][0]['basis']);
        Livewire::test(ViewContactRequest::class, ['record' => $lead->id])
            ->assertSee($result['orders'][0]['url'], false)
            ->assertDontSee('/admin/orders/'.$order->id.'"', false);
    }

    public function test_parent_chat_poll_does_not_repeat_orders_lookup_and_panel_refresh_finds_new_order(): void
    {
        $this->actor();
        $lead = $this->lead('+375290000011', ['external_source' => 'telegram_bot', 'external_id' => 'synthetic-poll']);
        $dialog = Livewire::test(ContactRequestDialog::class, ['contactRequestId' => $lead->id]);
        $queries = [];
        DB::listen(function ($event) use (&$queries) {
            if (str_contains($event->sql, 'orders')) {
                $queries[] = $event->sql;
            }
        });
        $dialog->call('$refresh');
        $this->assertSame([], $queries);
        $this->order('SYNTH-NEW-ORDER', '+375290000011');
        Livewire::test(ContactRequestContextPanel::class, ['contactRequestId' => $lead->id])
            ->assertSee('SYNTH-NEW-ORDER')->assertSee('Обновить связи')->call('$refresh')->assertSee('SYNTH-NEW-ORDER');
    }

    public function test_national_phone_format_matches_full_number_without_suffix_search(): void
    {
        $actor = $this->actor();
        $lead = $this->lead('0290000011');
        $order = $this->order('SYNTH-NATIONAL', '+375290000011');
        $this->order('SYNTH-SUFFIX-OTHER', '+375440000011');
        $result = app(ContactRequestContext::class)->inspect($lead, $actor);
        $this->assertSame('+375290000011', $result['phone']);
        $this->assertSame([$order->id], array_column($result['orders'], 'id'));
    }
}
