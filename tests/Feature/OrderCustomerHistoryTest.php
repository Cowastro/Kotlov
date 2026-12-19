<?php

namespace Tests\Feature;

use App\Filament\Resources\DealByOrders\Pages\ViewDealByOrder;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Livewire\OrderCustomerHistoryPanel;
use App\Models\CommercialDocument;
use App\Models\ContactRequest;
use App\Models\CrmMailbox;
use App\Models\CrmMailThread;
use App\Models\DealByOrderInbox;
use App\Models\Order;
use App\Models\Supplier;
use App\Models\SupplierOrderRequest;
use App\Models\User;
use App\Services\Crm\OrderCustomerHistory;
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

class OrderCustomerHistoryTest extends TestCase
{
    use RefreshDatabase;

    private CrmMailbox $sharedMailbox;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->sharedMailbox = CrmMailbox::create(['name' => 'Shared demo', 'email' => 'shared@example.test', 'imap_host' => 'imap.example.test', 'username' => 'demo', 'password' => 'fake', 'is_enabled' => true]);
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Notification::fake();
    }

    private function order(array $extra = []): Order
    {
        return Order::withoutEvents(fn () => Order::create($extra + ['number' => 'SYNTH-HISTORY-ORDER', 'status' => 'checking',
            'customer_name' => 'Demo customer', 'customer_phone' => '+375291110011', 'customer_email' => 'buyer@example.test', 'total' => 100]));
    }

    private function lead(array $extra = []): ContactRequest
    {
        $lead = ContactRequest::create($extra + ['name' => 'Demo contact', 'phone' => null, 'message' => 'Synthetic only', 'source' => 'quick_callback', 'status' => 'new']);
        if (isset($extra['order_id'])) {
            $lead->forceFill(['order_id' => $extra['order_id']])->save();
        }

        return $lead;
    }

    private function thread(string $subject, array $extra = []): CrmMailThread
    {
        return CrmMailThread::withoutEvents(fn () => CrmMailThread::create($extra + ['mailbox_id' => $this->sharedMailbox->id, 'thread_key' => fake()->uuid(), 'subject' => $subject,
            'participant_email' => 'other@example.test', 'status' => 'new', 'last_message_at' => now()]));
    }

    public function test_order_card_shows_explicit_history_without_contacts_or_any_writes(): void
    {
        $order = $this->order(['customer_phone' => '', 'customer_email' => null]);
        $lead = $this->lead(['order_id' => $order->id]);
        $thread = $this->thread('Demo explicit mail', ['order_id' => $order->id]);
        $before = [Order::all()->toArray(), ContactRequest::all()->toArray(), CrmMailThread::all()->toArray()];
        $writes = [];
        DB::listen(function ($event) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $event->sql)) {
                $writes[] = $event->sql;
            }
        });
        $result = app(OrderCustomerHistory::class)->inspect($order, auth()->user());
        $this->assertSame([$lead->id], array_column($result['requests']['entries'], 'id'));
        $this->assertSame([$thread->id], array_column($result['mail']['entries'], 'id'));
        $this->assertTrue($result['requests']['entries'][0]['explicit']);
        $this->assertTrue($result['mail']['entries'][0]['explicit']);
        Livewire::test(ViewOrder::class, ['record' => $order->id])->assertSee('Обращения и переписка клиента')
            ->assertSee('Обращение №'.$lead->id)->assertSee('Demo explicit mail')->assertSee('Привязано к заказу')
            ->assertSee('/admin/contact-requests/'.$lead->id.'"', false)->assertSee('/admin/crm-mail-threads/'.$thread->id.'"', false);
        $this->assertSame($before, [Order::all()->toArray(), ContactRequest::all()->toArray(), CrmMailThread::all()->toArray()]);
        $this->assertSame([], $writes);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        $this->assertDatabaseCount('order_status_sms', 0);
    }

    public function test_exact_contact_candidates_and_other_order_binding_are_not_claimed_as_current_deal(): void
    {
        $order = $this->order();
        $other = $this->order(['number' => 'SYNTH-OTHER']);
        $phone = $this->lead(['phone' => '8 (029) 111-00-11', 'order_id' => $other->id, 'external_source' => 'telegram_bot', 'external_id' => 'demo-telegram']);
        $email = $this->lead(['email' => ' Buyer@Example.test ']);
        $this->lead(['phone' => '+375441110011', 'message' => 'Text +375291110011']);
        $mail = $this->thread('Demo email history', ['participant_email' => 'BUYER@example.test', 'order_id' => $other->id]);
        $this->thread('buyer@example.test only in subject', ['participant_email' => 'wrong@example.test']);
        $result = app(OrderCustomerHistory::class)->inspect($order, auth()->user());
        $this->assertEqualsCanonicalizing([$phone->id, $email->id], array_column($result['requests']['entries'], 'id'));
        $entry = collect($result['requests']['entries'])->firstWhere('id', $phone->id);
        $this->assertFalse($entry['explicit']);
        $this->assertTrue($entry['other_order']);
        $this->assertSame([$mail->id], array_column($result['mail']['entries'], 'id'));
        $this->assertFalse($result['mail']['entries'][0]['explicit']);
        Livewire::test(OrderCustomerHistoryPanel::class, ['orderId' => $order->id])->assertSee('Совпадение по телефону')
            ->assertSee('Совпадение по email')->assertSee('Есть привязка к другому заказу');
        $this->assertSame($other->id, $phone->fresh()->order_id);
    }

    public function test_private_mailbox_is_not_exposed_even_by_explicit_order_link(): void
    {
        $order = $this->order();
        $other = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $box = CrmMailbox::create(['name' => 'Private demo', 'email' => 'private@example.test', 'imap_host' => 'imap.example.test', 'username' => 'demo', 'password' => 'fake', 'is_enabled' => true]);
        $box->users()->attach($other);
        $this->thread('Private hidden subject', ['mailbox_id' => $box->id, 'order_id' => $order->id, 'participant_email' => 'buyer@example.test']);
        $shared = $this->thread('Shared demo subject', ['participant_email' => 'buyer@example.test']);
        $result = app(OrderCustomerHistory::class)->inspect($order, auth()->user());
        $this->assertSame([$shared->id], array_column($result['mail']['entries'], 'id'));
        Livewire::test(OrderCustomerHistoryPanel::class, ['orderId' => $order->id])->assertDontSee('Private hidden subject')->assertSee('Shared demo subject');
    }

    public function test_supplier_request_and_order_quote_are_explicit_sources_without_chain_guessing(): void
    {
        $order = $this->order(['customer_email' => null, 'customer_phone' => '']);
        $supplierRecord = Supplier::create(['code' => 'history-demo', 'name' => 'Demo supplier', 'is_active' => true]);
        $request = SupplierOrderRequest::withoutEvents(fn () => SupplierOrderRequest::create(['order_id' => $order->id, 'supplier_id' => $supplierRecord->id, 'supplier_name' => 'Demo supplier', 'number' => 'SYNTH-REQ', 'status' => 'draft', 'route' => 'supplier_purchase']));
        $supplier = $this->thread('Demo supplier request', ['supplier_order_request_id' => $request->id]);
        $quoteThread = $this->thread('Demo quote origin');
        $doc = CommercialDocument::withoutEvents(fn () => CommercialDocument::create(['number' => 'SYNTH-QUOTE', 'issued_at' => today(), 'seller_snapshot' => [], 'type' => 'quote', 'status' => 'draft', 'client_name' => 'Demo', 'crm_mail_thread_id' => $quoteThread->id]));
        $order->forceFill(['commercial_document_id' => $doc->id])->saveQuietly();
        $this->thread('Unproven child branch', ['source_thread_id' => $quoteThread->id]);
        $result = app(OrderCustomerHistory::class)->inspect($order->fresh(), auth()->user());
        $this->assertEqualsCanonicalizing([$supplier->id, $quoteThread->id], array_column($result['mail']['entries'], 'id'));
        $this->assertSame('По запросу поставщику', collect($result['mail']['entries'])->firstWhere('id', $supplier->id)['basis']);
        $this->assertSame('Через КП заказа', collect($result['mail']['entries'])->firstWhere('id', $quoteThread->id)['basis']);
    }

    public function test_foreign_orders_contacts_and_denied_records_remain_hidden(): void
    {
        $order = $this->order();
        $other = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->lead(['phone' => '+375291110011', 'responsible_user_id' => $other->id]);
        $denied = $this->thread('Denied record', ['order_id' => $order->id]);
        $actor = auth()->user();
        Gate::swap(new \Illuminate\Auth\Access\Gate(app(), fn () => $actor));
        Gate::before(fn ($user, $ability, $args) => $ability === 'view' && ($args[0] ?? null) instanceof CrmMailThread && $args[0]->id === $denied->id ? false : null);
        Gate::before(fn ($user, $ability, $args) => AdminRoleAccess::authorize($user, $ability, $args));
        $result = app(OrderCustomerHistory::class)->inspect($order, $actor);
        $this->assertSame([], $result['requests']['entries']);
        $this->assertSame([], $result['mail']['entries']);
        $order->forceFill(['manager_id' => $other->id])->saveQuietly();
        $this->assertFalse(app(OrderCustomerHistory::class)->inspect($order->fresh(), $actor)['allowed']);
        $this->actingAs(User::factory()->create(['role' => 'client', 'is_active' => true]));
        $this->assertFalse(app(OrderCustomerHistory::class)->inspect($order, auth()->user())['allowed']);
    }

    public function test_missing_contacts_do_not_match_names_and_deal_by_uses_the_same_history_block(): void
    {
        $order = $this->order(['number' => 'DBY-SYNTH', 'customer_email' => null, 'customer_phone' => '']);
        DealByOrderInbox::create(['remote_order_id' => 'demo-history', 'order_id' => $order->id, 'first_seen_at' => now(), 'last_seen_at' => now(), 'payload_hash' => hash('sha256', 'demo'), 'payload' => []]);
        $this->lead(['name' => 'Demo customer']);
        $this->thread('Demo customer');
        $result = app(OrderCustomerHistory::class)->inspect($order, auth()->user());
        $this->assertSame([], $result['requests']['entries']);
        $this->assertSame([], $result['mail']['entries']);
        $lead = $this->lead(['order_id' => $order->id]);
        Livewire::test(ViewDealByOrder::class, ['record' => $order->id])->assertSee('Обращения и переписка клиента')->assertSee('Обращение №'.$lead->id);
    }

    public function test_history_is_limited_and_explicit_mail_is_kept_before_newer_email_candidates(): void
    {
        $order = $this->order();
        $explicit = $this->thread('Older explicit', ['order_id' => $order->id, 'last_message_at' => now()->subYear()]);
        for ($i = 0; $i < 22; $i++) {
            $this->thread('Candidate '.$i, ['participant_email' => 'buyer@example.test']);
        }
        $result = app(OrderCustomerHistory::class)->inspect($order, auth()->user());
        $this->assertCount(20, $result['mail']['entries']);
        $this->assertTrue($result['mail']['more']);
        $this->assertSame($explicit->id, $result['mail']['entries'][0]['id']);
        $this->assertCount(1, array_filter($result['mail']['entries'], fn ($entry) => $entry['id'] === $explicit->id));
    }

    public function test_manual_refresh_finds_new_history_without_duplicates_or_overwriting_notes(): void
    {
        $order = $this->order(['admin_comment' => 'Keep manager note']);
        $panel = Livewire::test(OrderCustomerHistoryPanel::class, ['orderId' => $order->id])->assertSee('Доступных записей не найдено.');
        $lead = $this->lead(['phone' => '+375291110011']);
        $panel->call('$refresh')->assertSee('Обращение №'.$lead->id);
        $panel->call('$refresh')->assertSee('Обращение №'.$lead->id);
        $this->assertCount(1, app(OrderCustomerHistory::class)->inspect($order, auth()->user())['requests']['entries']);
        $this->assertNull($lead->fresh()->order_id);
        $this->assertSame('Keep manager note', $order->fresh()->admin_comment);
    }
}
