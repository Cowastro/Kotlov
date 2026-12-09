<?php

namespace Tests\Feature;

use App\Filament\Resources\ContactRequests\Pages\ViewContactRequest;
use App\Livewire\ContactRequestDialog;
use App\Models\ContactRequest;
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
        return ContactRequest::create($extra + ['name' => 'Synthetic contact', 'phone' => $phone, 'message' => 'Test', 'source' => 'quick_callback', 'status' => 'new']);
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
}
