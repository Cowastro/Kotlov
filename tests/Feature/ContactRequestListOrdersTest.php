<?php

namespace Tests\Feature;

use App\Filament\Resources\ContactRequests\Pages\ListContactRequests;
use App\Models\ContactRequest;
use App\Models\DealByOrderInbox;
use App\Models\Order;
use App\Models\User;
use App\Services\Crm\ContactRequestContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class ContactRequestListOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://kotlov.by']);
        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true, 'telegram_username' => 'demo_manager']));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
    }

    private function lead(string $name, ?string $phone, array $extra = []): ContactRequest
    {
        $lead = ContactRequest::create($extra + ['name' => $name, 'phone' => $phone, 'message' => 'Synthetic request',
            'source' => 'quick_callback', 'status' => 'new', 'needs_attention' => true]);
        if (isset($extra['order_id'])) {
            $lead->forceFill(['order_id' => $extra['order_id']])->save();
        }

        return $lead;
    }

    private function order(string $number, string $phone, array $extra = []): Order
    {
        return Order::withoutEvents(fn () => Order::create($extra + ['number' => $number, 'customer_name' => 'Synthetic customer',
            'customer_phone' => $phone, 'status' => 'cancelled', 'total' => 100]));
    }

    public function test_list_shows_numbers_statuses_and_correct_order_links_without_changes_or_sends(): void
    {
        $web = $this->order('SYNTH-WEB-ORDER', '+375291110011');
        $deal = $this->order('DBY-SYNTH-ORDER', '8 (029) 111-00-11');
        DealByOrderInbox::create(['remote_order_id' => 'demo-list', 'order_id' => $deal->id,
            'first_seen_at' => now(), 'last_seen_at' => now(), 'payload_hash' => hash('sha256', 'demo'), 'payload' => []]);
        $lead = $this->lead('Demo conversation', '+375291110011', ['external_source' => 'telegram_bot', 'external_id' => 'demo-list-chat', 'order_id' => $web->id]);
        $before = [ContactRequest::all()->toArray(), Order::all()->toArray()];
        Livewire::test(ListContactRequests::class)->assertTableColumnVisible('related_orders')
            ->assertCanSeeTableRecords([$lead])->assertSee('SYNTH-WEB-ORDER')->assertSee('DBY-SYNTH-ORDER')->assertSee('Отменён')
            ->assertSee('Привязан')->assertSee('По телефону')
            ->assertSee('/admin/orders/'.$web->id.'"', false)
            ->assertSee('/admin/deal-by-orders/'.$deal->id.'"', false);
        $this->assertSame($before, [ContactRequest::all()->toArray(), Order::all()->toArray()]);
        $this->assertDatabaseCount('order_status_sms', 0);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_bulk_page_lookup_is_constant_queries_even_for_legacy_manager_names(): void
    {
        $leads = collect();
        for ($i = 0; $i < 20; $i++) {
            $phone = '+37529'.str_pad((string) $i, 7, '0', STR_PAD_LEFT);
            $leads->push($this->lead('Demo '.$i, $phone));
            $this->order('SYNTH-BATCH-'.$i, $phone, ['assigned_to' => '@demo_manager']);
        }
        $queries = [];
        $writes = [];
        DB::listen(function ($event) use (&$queries, &$writes): void {
            if (preg_match('/^select /i', $event->sql)) {
                $queries[] = $event->sql;
            }
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $event->sql)) {
                $writes[] = $event->sql;
            }
        });
        $result = app(ContactRequestContext::class)->ordersForPage($leads, auth()->user());
        $this->assertCount(20, $result);
        foreach ($result as $entry) {
            $this->assertCount(1, $entry['orders']);
        }
        $this->assertLessThanOrEqual(3, count($queries), implode("\n", $queries));
        $this->assertSame([], $writes);
        $queries = [];
        Livewire::test(ListContactRequests::class)->assertTableColumnVisible('related_orders');
        $poolQueries = array_filter($queries, fn ($sql) => str_contains($sql, 'customer_phone')
            && preg_match('/from [`"]orders[`"]/', $sql));
        $this->assertCount(1, $poolQueries, implode("\n", $queries));

    }

    public function test_search_and_refresh_do_not_reuse_another_pages_orders(): void
    {
        $alpha = $this->lead('Alpha demo', '+375291110011');
        $beta = $this->lead('Beta demo', '+375291110022');
        $this->order('SYNTH-ALPHA-ORDER', '+375291110011');
        $this->order('SYNTH-BETA-ORDER', '+375291110022');
        $page = Livewire::test(ListContactRequests::class)->searchTable('Alpha demo')
            ->assertCanSeeTableRecords([$alpha])->assertCanNotSeeTableRecords([$beta])
            ->assertSee('SYNTH-ALPHA-ORDER')->assertDontSee('SYNTH-BETA-ORDER');
        $page->searchTable('Beta demo')->assertSee('SYNTH-BETA-ORDER')->assertDontSee('SYNTH-ALPHA-ORDER');
        $this->order('SYNTH-BETA-FRESH', '+375291110022');
        $page->call('$refresh')->assertSee('SYNTH-BETA-FRESH');
    }

    public function test_no_contacts_and_foreign_owned_or_denied_orders_are_not_disclosed(): void
    {
        $other = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $lead = $this->lead('Demo without contacts', null);
        $same = $this->lead('Demo same contact', '+375291110011');
        $this->order('SYNTH-FOREIGN-ORDER', '+375291110011', ['manager_id' => $other->id]);
        $this->order('SYNTH-SUFFIX-OTHER', '+375441110011');
        Livewire::test(ListContactRequests::class)->assertCanSeeTableRecords([$lead, $same])
            ->assertDontSee('SYNTH-FOREIGN-ORDER')->assertDontSee('SYNTH-SUFFIX-OTHER');
        $result = app(ContactRequestContext::class)->ordersForPage([$lead, $same], auth()->user());
        $this->assertSame([], $result[$lead->id]['orders']);
        $this->assertSame([], $result[$same->id]['orders']);
    }

    public function test_email_and_linked_order_without_phone_remain_distinct_and_cell_is_compact(): void
    {
        $explicit = $this->order('SYNTH-EXPLICIT-FIRST', '+375291110055');
        $lead = $this->lead('Email demo', null, ['order_id' => $explicit->id, 'email' => 'Buyer@Example.test']);
        for ($i = 0; $i < 4; $i++) {
            $this->order('SYNTH-EMAIL-'.$i, '+375291110099', ['customer_email' => 'buyer@example.test']);
        }
        $result = app(ContactRequestContext::class)->ordersForPage([$lead], auth()->user());
        $this->assertSame('SYNTH-EXPLICIT-FIRST', $result[$lead->id]['orders'][0]['label']);
        Livewire::test(ListContactRequests::class)->assertSee('SYNTH-EXPLICIT-FIRST')->assertSee('По email')
            ->assertSee('Все заказы в обращении')->assertDontSee('SYNTH-EMAIL-0');
    }
}
