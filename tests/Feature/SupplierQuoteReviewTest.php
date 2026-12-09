<?php

namespace Tests\Feature;

use App\Filament\Resources\CrmMailThreads\Pages\ViewCrmMailThread;
use App\Models\Category;
use App\Models\CommercialDocument;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\OfficeAssistantCase;
use App\Models\OfficeAssistantDraft;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\CommercialDocuments\CommercialDocumentReadiness;
use App\Services\OfficeAssistant\AssistantOwnership;
use App\Services\OfficeAssistant\AssistantWorkflow;
use App\Services\OfficeAssistant\SupplierQuoteReview;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class SupplierQuoteReviewTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(bool $voltage = false): array
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Queue::fake();
        Storage::fake('local');
        config(['office_assistant.enabled' => false, 'mail_intent.enabled' => false]);
        Artisan::call('crm:assistant-install');
        $assistant = User::where('service_key', AssistantOwnership::SERVICE_KEY)->sole();
        $actor = User::factory()->create(['role' => 'manager', 'is_crm_user' => true, 'is_active' => true]);
        $this->actingAs($actor);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $box = CrmMailbox::create(['name' => 'Synthetic shared', 'email' => 'info@fixture.test', 'username' => 'fixture', 'is_enabled' => true]);
        config(['office_assistant.enabled' => true, 'office_assistant.start_at' => now()->subMinute()->toIso8601String(), 'office_assistant.mailbox_ids' => [$box->id]]);
        DB::table('office_assistant_controls')->where('id', 1)->update(['paused' => false]);
        $root = CrmMailThread::create(['thread_key' => 'synthetic-1580', 'mailbox_id' => $box->id, 'participant_email' => 'client@fixture.test', 'participant_name' => 'Synthetic buyer', 'subject' => 'Three exact positions', 'status' => 'in_progress', 'assigned_user_id' => $assistant->id]);
        CrmMailMessage::create(['thread_id' => $root->id, 'mailbox_id' => $box->id, 'direction' => 'incoming', 'from_email' => 'client@fixture.test', 'message_id' => 'client@fixture.test',
            'text_body' => "RELAY-001;2\nCONTACT-002;3\nTERMINAL-003;4\nTERMINAL-003: PT/5 500 В\nBUYER-PRIVATE-DETAILS",
            'received_at' => now()]);
        $category = Category::create(['name' => 'Synthetic technical parts', 'slug' => 'synthetic-quote-parts', 'is_active' => true]);
        $supplier = Supplier::create(['name' => 'Synthetic supplier', 'code' => 'synthetic-quote', 'is_active' => true]);
        $lines = [];
        foreach (['RELAY-001' => 'Synthetic relay', 'CONTACT-002' => 'Synthetic contact', 'TERMINAL-003' => 'Terminal PT/5'] as $sku => $name) {
            $product = Product::create(['category_id' => $category->id, 'sku' => $sku, 'name' => $name, 'slug' => strtolower($sku), 'price' => 100, 'is_active' => true]);
            $lines[] = ['product_id' => $product->id, 'sku' => $sku, 'requested_sku' => $sku, 'name' => $name, 'unit' => 'шт.',
                'quantity' => count($lines) + 2, 'unit_price' => 100, 'stock_confirmed' => false, 'supplier_id' => $supplier->id];
        }
        $case = OfficeAssistantCase::create(['mail_thread_id' => $root->id, 'assistant_id' => $assistant->id, 'state' => 'await_supplier', 'version' => 1, 'claimed_at' => now(), 'payload' => ['lines' => $lines, 'input_message_id' => $root->messages()->where('direction', 'incoming')->value('id')]]);
        $branch = CrmMailThread::create(['mailbox_id' => $box->id, 'source_thread_id' => $root->id, 'thread_key' => 'synthetic-1584', 'participant_email' => 'supplier@fixture.test', 'subject' => 'Supplier RFQ', 'status' => 'waiting', 'assigned_user_id' => $assistant->id]);
        $draft = OfficeAssistantDraft::create(['case_id' => $case->id, 'version' => 1, 'key' => 'supplier:synthetic', 'kind' => 'supplier_request', 'state' => 'sent', 'mail_thread_id' => $branch->id,
            'payload' => ['supplier_id' => $supplier->id, 'recipient' => 'supplier@fixture.test', 'price_basis' => 'final_byn', 'subject' => 'Supplier RFQ', 'body' => 'Three positions only', 'requested_lines' => $lines]]);
        CrmMailMessage::create(['thread_id' => $branch->id, 'mailbox_id' => $box->id, 'direction' => 'outgoing', 'from_email' => $box->email, 'message_id' => 'rfq@fixture.test', 'sent_at' => now(), 'text_body' => 'Three positions only', 'to' => [['email' => 'supplier@fixture.test']]]);
        $date = now()->addDay()->toDateString();
        $invoice = ["RELAY-001;2;7.13;BYN;{$date};подтверждено", "CONTACT-002;3;11.27;BYN;{$date};подтверждено",
            "TERMINAL-003;4;33.49;BYN;{$date};подтверждено", 'TERMINAL-003: PT/5'.($voltage ? ' 500 В' : '')];
        $this->invoice($invoice);
        $reply = CrmMailMessage::create(['thread_id' => $branch->id, 'mailbox_id' => $box->id, 'direction' => 'incoming',
            'message_id' => 'supplier-reply@fixture.test', 'from_email' => 'supplier@fixture.test', 'in_reply_to' => 'rfq@fixture.test',
            'received_at' => now()->addSecond(), 'text_body' => 'Подтверждаем позиции по приложенному счёту.',
            'metadata' => ['attachments' => [['name' => 'supplier-invoice.docx', 'path' => 'crm-mail-attachments/supplier-invoice.docx', 'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']]]]);
        app(AssistantWorkflow::class)->message($reply->id);
        Queue::fake();

        return [$actor, $root, $case->fresh(), $reply, $lines, $draft];
    }

    private function invoice(array $rows): void
    {
        $path = Storage::disk('local')->path('crm-mail-attachments/supplier-invoice.docx');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $xml = '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>';
        foreach ($rows as $row) {
            $xml .= '<w:p><w:r><w:t>'.htmlspecialchars($row, ENT_XML1).'</w:t></w:r></w:p>';
        }
        $zip->addFromString('word/document.xml', $xml.'</w:body></w:document>');
        $zip->close();
    }

    public function test_missing_500_volt_characteristic_is_concrete_and_blocks_full_quote(): void
    {
        [$actor, $root, $case, $reply, $lines] = $this->fixture();
        $review = app(SupplierQuoteReview::class)->inspect($case, $actor);
        $this->assertFalse($review['ready']);
        $this->assertStringContainsString('TERMINAL-003: не подтверждено 500V', implode(' ', $review['issues']));
        $this->assertSame('manager_decision', $case->fresh()->state);
        $this->assertDatabaseCount('commercial_documents', 0);
        $this->assertSame(0, $case->drafts()->whereIn('kind', ['invoice', 'customer_mail'])->count());
        Livewire::test(ViewCrmMailThread::class, ['record' => $root->id])
            ->assertSee('500V')->assertSee('supplier-invoice.docx')->assertActionVisible('prepareSupplierQuote')
            ->callAction('prepareSupplierQuote', data: ['version' => 1, 'fingerprint' => $review['fingerprint'],
                'prices' => array_map(fn ($l) => ['product_id' => $l['product_id'], 'unit_price' => 100], $lines), 'approved' => true])
            ->assertHasActionErrors(['prices']);
        $this->assertDatabaseCount('commercial_documents', 0);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_confirmed_invoice_and_approved_retail_prices_create_exactly_one_native_quote(): void
    {
        [$actor, $root, $case, $reply, $lines] = $this->fixture(true);
        $service = app(SupplierQuoteReview::class);
        $review = $service->inspect($case, $actor);
        $this->assertSame([], $review['issues']);
        $prices = array_map(fn ($l) => ['product_id' => $l['product_id'], 'unit_price' => 100], $lines);
        Livewire::test(ViewCrmMailThread::class, ['record' => $root->id])
            ->callAction('prepareSupplierQuote', data: ['version' => 1, 'fingerprint' => $review['fingerprint'], 'prices' => $prices, 'approved' => true])
            ->assertHasNoActionErrors();
        $quote = CommercialDocument::sole();
        $this->assertSame('quote', $quote->type);
        $this->assertSame('draft', $quote->status);
        $this->assertSame($root->id, $quote->crm_mail_thread_id);
        $this->assertSame(3, $quote->items()->count());
        $this->assertStringContainsString('500V', $quote->items()->where('sku', 'TERMINAL-003')->value('name'));
        $this->assertEquals(900, $quote->total);
        $this->assertStringContainsString('Подтверждённые сроки комплектации:', $quote->delivery_terms);
        $this->assertStringContainsString('TERMINAL-003: '.now()->addDay()->format('d.m.Y'), $quote->delivery_terms);
        $this->assertStringContainsString('доставки или самовывоза согласовываются отдельно', $quote->delivery_terms);
        $this->assertSame($quote->id, $service->prepare($case->id, 1, $review['fingerprint'], $prices, true, $actor)->id);
        app(AssistantWorkflow::class)->message($reply->id);
        $this->assertDatabaseCount('commercial_documents', 1);
        $this->assertSame(1, $case->drafts()->where('kind', 'invoice')->where('state', 'review')->count());
        $public = json_encode($quote->toArray(), JSON_UNESCAPED_UNICODE).json_encode($quote->items()->get()->toArray(), JSON_UNESCAPED_UNICODE);
        foreach (['7.13', '11.27', '33.49', 'BUYER-PRIVATE-DETAILS', 'supplier-invoice.docx', 'purchase_cost_byn'] as $private) {
            $this->assertStringNotContainsString($private, $public);
        }
        $this->assertNull($quote->sent_at);
        $this->assertNull($quote->sent_mail_message_id);
        $this->assertDatabaseCount('commercial_document_portal_links', 0);
        $this->assertSame(0, CrmMailMessage::where('direction', 'draft')->count());
        $this->assertSame([], $service->documentIssues($quote));
        $root->update(['assigned_user_id' => $actor->id]);
        $this->assertSame([], $service->documentIssues($quote));
        $reply->update(['text_body' => 'TERMINAL-003: уточнение, 250 В вместо 500 В.']);
        $this->assertNotEmpty($service->documentIssues($quote));
        $this->assertContains('подтверждения поставщика или исходная заявка изменились — повторно сверьте КП по сделке',
            app(CommercialDocumentReadiness::class)->issues($quote));

        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_retail_approval_and_current_manager_permissions_are_required(): void
    {
        [$actor, $root, $case, $reply, $lines] = $this->fixture(true);
        $service = app(SupplierQuoteReview::class);
        $review = $service->inspect($case, $actor);
        $prices = array_map(fn ($line) => ['product_id' => $line['product_id'], 'unit_price' => 100], $lines);
        Livewire::test(ViewCrmMailThread::class, ['record' => $root->id])
            ->callAction('prepareSupplierQuote', data: ['version' => 1, 'fingerprint' => $review['fingerprint'], 'prices' => $prices, 'approved' => false])
            ->assertHasActionErrors(['approved']);
        $this->assertDatabaseCount('commercial_documents', 0);
        User::whereKey($actor->id)->update(['role' => 'client']);
        $this->assertTrue($actor->isManager());
        $this->assertFalse($service->canReview($case, $actor));
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_mentioning_500_volt_as_unconfirmed_is_not_evidence_for_quote(): void
    {
        [$actor, $root, $case, $reply, $lines] = $this->fixture(true);
        $reply->update(['text_body' => 'TERMINAL-003: PT/5 500 В не подтверждено, уточняем.']);
        $review = app(SupplierQuoteReview::class)->inspect($case, $actor);
        $this->assertFalse($review['ready']);
        $this->assertStringContainsString('вопрос или отрицание', implode(' ', $review['issues']));
        $this->assertDatabaseCount('commercial_documents', 0);
        Http::assertNothingSent();
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_one_partial_supplier_cannot_confirm_characteristics_for_the_other_part(): void
    {
        [$actor, $root, $case, $reply, $lines, $draft] = $this->fixture(true);
        $box = $root->mailbox;
        $date = now()->addDay()->toDateString();
        $a = CrmMailMessage::create(['thread_id' => $draft->mail_thread_id, 'mailbox_id' => $box->id, 'direction' => 'incoming',
            'from_email' => 'supplier@fixture.test', 'message_id' => 'partial-a@fixture.test', 'in_reply_to' => 'rfq@fixture.test',
            'received_at' => now()->addMinute(), 'text_body' => "RELAY-001;2;7.13;BYN;{$date};подтверждено\nCONTACT-002;3;11.27;BYN;{$date};подтверждено\nTERMINAL-003;2;33.49;BYN;{$date};подтверждено\nTERMINAL-003: PT/5 500 В"]);
        app(AssistantWorkflow::class)->message($a->id);
        $branch = CrmMailThread::create(['mailbox_id' => $box->id, 'source_thread_id' => $root->id, 'thread_key' => 'synthetic-second-supplier',
            'participant_email' => 'second@fixture.test', 'subject' => 'Independent supplier', 'status' => 'waiting', 'assigned_user_id' => $case->assistant_id]);
        $supplier = Supplier::create(['name' => 'Second synthetic supplier', 'code' => 'synthetic-second', 'is_active' => true]);
        $b = OfficeAssistantDraft::create(['case_id' => $case->id, 'version' => 1, 'key' => 'supplier:second', 'kind' => 'supplier_request',
            'state' => 'sent', 'mail_thread_id' => $branch->id, 'payload' => ['supplier_id' => $supplier->id, 'recipient' => 'second@fixture.test',
                'price_basis' => 'final_byn', 'requested_lines' => [$lines[2]]]]);
        CrmMailMessage::create(['thread_id' => $branch->id, 'mailbox_id' => $box->id, 'direction' => 'outgoing', 'from_email' => $box->email,
            'message_id' => 'rfq-b@fixture.test', 'sent_at' => now(), 'text_body' => 'Independent request', 'to' => [['email' => 'second@fixture.test']]]);
        $payload = $case->fresh()->payload;
        $payload['selected_supplier_draft_ids'] = [$draft->id, $b->id];
        $case->update(['payload' => $payload]);
        $incoming = CrmMailMessage::create(['thread_id' => $branch->id, 'mailbox_id' => $box->id, 'direction' => 'incoming',
            'from_email' => 'second@fixture.test', 'message_id' => 'partial-b@fixture.test', 'in_reply_to' => 'rfq-b@fixture.test',
            'received_at' => now()->addMinutes(2), 'text_body' => "TERMINAL-003;2;33.49;BYN;{$date};подтверждено\nTERMINAL-003: PT/5"]);
        app(AssistantWorkflow::class)->message($incoming->id);
        $review = app(SupplierQuoteReview::class)->inspect($case->fresh(), $actor);
        $terminal = collect($review['rows'])->firstWhere('sku', 'TERMINAL-003');
        $this->assertEquals(4, $terminal['purchase_quantity']);
        $this->assertSame(['500V'], $terminal['missing']);
        $this->assertFalse($review['ready']);
        $this->assertDatabaseCount('commercial_documents', 0);
    }

    public function test_new_customer_input_does_not_replace_original_requirements_silently(): void
    {
        [$actor, $root, $case] = $this->fixture(true);
        CrmMailMessage::create(['thread_id' => $root->id, 'mailbox_id' => $root->mailbox_id, 'direction' => 'incoming',
            'from_email' => 'client@fixture.test', 'message_id' => 'new-customer@fixture.test', 'received_at' => now()->addMinute(),
            'text_body' => 'Измените количество.']);
        $review = app(SupplierQuoteReview::class)->inspect($case, $actor);
        $this->assertFalse($review['ready']);
        $this->assertStringContainsString('Есть новое входящее клиента', implode(' ', $review['issues']));
        $this->assertContains('500V', $review['rows'][2]['required']);
        $this->assertDatabaseCount('commercial_documents', 0);
    }

    public function test_changed_source_and_foreign_owner_cannot_prepare_quote(): void
    {
        [$actor, $root, $case, $reply, $lines] = $this->fixture(true);
        $service = app(SupplierQuoteReview::class);
        $review = $service->inspect($case, $actor);
        $reply->update(['text_body' => 'Условия изменились. Требуется уточнение.']);
        try {
            $service->prepare($case->id, 1, $review['fingerprint'], array_map(fn ($l) => ['product_id' => $l['product_id'], 'unit_price' => 100], $lines), true, $actor);
            $this->fail('Stale evidence accepted');
        } catch (RuntimeException) {
        }
        $root->update(['assigned_user_id' => $actor->id]);
        $this->assertFalse($service->canReview($case, $actor));
        Livewire::test(ViewCrmMailThread::class, ['record' => $root->id])->assertActionHidden('prepareSupplierQuote');
        $this->assertDatabaseCount('commercial_documents', 0);
    }
}
