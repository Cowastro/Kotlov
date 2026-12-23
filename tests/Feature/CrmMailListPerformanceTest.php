<?php

namespace Tests\Feature;

use App\Filament\Resources\CrmMailThreads\CrmMailThreadResource;
use App\Filament\Resources\CrmMailThreads\Pages\ListCrmMailThreads;
use App\Models\CrmMailbox;
use App\Models\User;
use App\Services\CrmMail\CrmMailClientContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class CrmMailListPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_uses_one_document_query_and_loads_only_the_requested_menu(): void
    {
        config(['office_assistant.enabled' => true]);
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true, 'is_crm_user' => true]);
        $this->actingAs($manager);
        $box = CrmMailbox::create(['name' => 'Shared', 'email' => 'team@example.com', 'username' => 'team']);
        $private = CrmMailbox::create(['name' => 'Private', 'email' => 'other@example.com', 'username' => 'other']);
        $private->users()->attach(User::factory()->create());
        foreach ([$box, $box, $private] as $i => $mailbox) {
            $thread = $mailbox->threads()->create([
                'thread_key' => hash('sha256', "list-$i"), 'status' => 'new', 'subject' => "Subject $i",
                'participant_email' => 'client@example.com', 'last_message_at' => now(),
            ]);
            $thread->messages()->create(['mailbox_id' => $mailbox->id, 'direction' => 'incoming',
                'from_email' => 'client@example.com', 'received_at' => now(), 'is_read' => false]);
            $threads[] = $thread;
        }
        $quote = $threads[0]->commercialDocuments()->create(['type' => 'quote', 'status' => 'sent']);
        $invoice = $threads[1]->commercialDocuments()->create(['type' => 'invoice', 'status' => 'draft']);
        $threads[2]->commercialDocuments()->create(['type' => 'quote', 'status' => 'sent']);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $page = Livewire::test(ListCrmMailThreads::class)->assertSuccessful()
            ->assertCanSeeTableRecords([$threads[0], $threads[1]])->assertCanNotSeeTableRecords([$threads[2]]);
        $rows = $page->instance()->getTableRecords()->getCollection()->keyBy('id');
        $row = $rows[$threads[0]->id];
        $this->assertFalse($row->relationLoaded('clientHistoryThreads'));
        $this->assertFalse($row->relationLoaded('latestMessage'));
        $this->assertSame('incoming', $row->list_direction);
        $this->assertStringNotContainsString('office_assistant_cases', implode(' ', array_column(DB::getQueryLog(), 'query')));
        $this->assertEqualsCanonicalizing([$quote->id, $invoice->id],
            app(CrmMailClientContext::class)->commercialDocuments($row)->pluck('id')->all());
        $this->assertSame($quote->id, CrmMailThreadResource::linkedQuote($row)?->id);
        $this->assertNull(CrmMailThreadResource::linkedQuote($rows[$threads[1]->id]));
        $queries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'commercial_documents'));
        DB::disableQueryLog();
        $this->assertCount(1, $queries);
        $page->assertDontSee('В потенциальные сделки')
            ->assertDontSee('Проверка почты')
            ->set('openMailMenu', $row->id)->assertSee('В потенциальные сделки')->assertSee('Виртуальный ассистент')
            ->callTableAction('close', $row);
        $this->assertSame('closed', $row->fresh()->status);
    }

    public function test_sidebar_prefetch_is_only_for_the_exact_mail_list_and_never_opens_threads(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true, 'is_crm_user' => true]));
        $html = $this->get('/admin')->assertOk()->getContent();
        $this->assertSame(1, preg_match('~<script type="speculationrules">(.*?)</script>~s', $html, $matches));
        $rules = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['prefetch' => [[
            'where' => ['and' => [
                ['href_matches' => '/admin/crm-mail-threads'],
                ['selector_matches' => 'a.fi-sidebar-item-btn:not([aria-current])'],
            ]],
            'eagerness' => 'moderate',
        ]]], $rules);
        $this->get('/admin/crm-mail-threads')->assertOk()->assertDontSee('speculationrules');
    }

    public function test_mail_timing_is_opt_in_for_the_list(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true, 'is_crm_user' => true]));
        $this->get('/admin/crm-mail-threads')->assertOk()->assertDontSee('CRM mail timings');
        $this->get('/admin/crm-mail-threads?mail_timing=1')->assertOk()->assertSee('CRM mail timings');
        $this->from(url('/admin').'?mail_timing=1')->get('/admin/crm-mail-threads')->assertOk()->assertSee('CRM mail timings');
    }

    public function test_cached_folder_counts_follow_access_and_personal_reads(): void
    {
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $other = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $box = CrmMailbox::create(['name' => 'Box', 'email' => 'team@example.com', 'username' => 'team']);
        $thread = $box->threads()->create(['thread_key' => 'list', 'status' => 'new', 'participant_email' => 'buyer@example.com']);
        $message = $thread->messages()->create(['mailbox_id' => $box->id, 'direction' => 'incoming',
            'from_email' => 'buyer@example.com', 'is_read' => false]);
        $this->actingAs($manager);
        $badge = fn ($key) => (int) (new ListCrmMailThreads)->getTabs()[$key]->getBadge();
        $this->assertSame(1, $badge('unread'));
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertSame(1, $badge('unread'));
        $this->assertStringNotContainsString('badge_thread', implode(' ', array_column(DB::getQueryLog(), 'query')));
        DB::disableQueryLog();
        $thread->recordOpenedMessages($manager->id, [$message->id]);
        $this->assertSame(0, $badge('unread'));
        $this->actingAs($other);
        $this->assertSame(1, $badge('unread'));
        $box->users()->attach($manager);
        $this->assertSame(0, $badge('incoming'));
    }
}
