<?php

namespace Tests\Feature;

use App\Filament\Resources\CommercialDocuments\CommercialDocumentResource;
use App\Filament\Resources\CommercialDocuments\Pages\CreateCommercialDocument;
use App\Filament\Resources\CommercialDocuments\Pages\ViewCommercialDocument;
use App\Filament\Resources\CrmMailThreads\CrmMailThreadResource;
use App\Filament\Resources\CrmMailThreads\Pages\ViewCrmMailThread;
use App\Models\Category;
use App\Models\CommercialContract;
use App\Models\CommercialDocument;
use App\Models\CrmMailbox;
use App\Models\CrmMailMessage;
use App\Models\CrmMailThread;
use App\Models\Product;
use App\Models\User;
use App\Services\CommercialContracts\CommercialContractGenerator;
use App\Services\CommercialDocuments\MailQuoteHandoff;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MailQuoteContractHandoffTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private CrmMailThread $thread;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Notification::fake();
        Storage::fake('local');
        $this->manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->actingAs($this->manager);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $box = CrmMailbox::create(['name' => 'Fixture shared', 'email' => 'shared@example.test', 'username' => 'fixture', 'is_enabled' => true]);
        $this->thread = CrmMailThread::create(['mailbox_id' => $box->id, 'thread_key' => 'synthetic-1571', 'subject' => 'Согласованное предложение',
            'participant_email' => 'buyer@example.test', 'participant_name' => 'Покупатель', 'status' => 'new', 'assigned_user_id' => $this->manager->id]);
        CrmMailMessage::create(['mailbox_id' => $box->id, 'thread_id' => $this->thread->id, 'direction' => 'outgoing', 'from_email' => 'shared@example.test',
            'message_id' => 'offer-1571@example.test', 'sent_at' => now()->subHour(), 'received_at' => now()->subHour(),
            'text_body' => "AFRISO 63802 × 1 шт. — 46,43 BYN\nElectrolux ETB-16 × 1 шт. — 140,00 BYN\nИтого: 186,43 BYN"]);
        CrmMailMessage::create(['mailbox_id' => $box->id, 'thread_id' => $this->thread->id, 'direction' => 'incoming',
            'from_email' => 'buyer@example.test', 'received_at' => now(), 'text_body' => 'Согласны на две позиции. Просим договор.']);
    }

    public function test_mail_action_to_standard_form_preserves_reviewed_rows_and_does_not_send_or_create_other_documents(): void
    {
        $source = app(MailQuoteHandoff::class)->prepare($this->thread);
        $this->assertCount(2, $source['items']);
        $this->assertNull($source['items'][0]['sku']);
        $this->assertNull($source['items'][0]['product_id']);
        $this->assertNull($source['items'][0]['vat_rate']);
        $source['reviewed'] = true;
        $source['items'] = array_map(fn ($row) => array_replace($row, ['vat_rate' => 20]), $source['items']);
        Livewire::test(ViewCrmMailThread::class, ['record' => $this->thread->id])
            ->callAction('mail_quote_handoff', data: $source)->assertHasNoActionErrors()
            ->assertRedirect(CommercialDocumentResource::getUrl('create', ['mail_thread' => $this->thread->id]));
        $this->assertDatabaseCount('commercial_documents', 0);
        $create = Livewire::withQueryParams(['mail_thread' => $this->thread->id])->test(CreateCommercialDocument::class)->assertSuccessful();
        $rows = collect($create->get('data.items'))->values();
        $this->assertSame(['AFRISO 63802', 'Electrolux ETB-16'], $rows->pluck('name')->all());
        $this->assertSame([46.43, 140.0], $rows->pluck('unit_price')->map(fn ($p) => (float) $p)->all());
        $this->assertSame('BYN', $create->get('data.currency'));
        $create->fillForm(['client_name' => 'Покупатель', 'client_company' => 'Тестовый покупатель', 'client_email' => 'buyer@example.test'])
            ->call('create')->assertHasNoFormErrors();
        $quote = CommercialDocument::sole();
        $this->assertEquals(186.43, $quote->total);
        $this->assertSame($this->thread->id, $quote->crm_mail_thread_id);
        $this->assertSame('quote', $quote->type);
        $this->assertSame('draft', $quote->status);
        $this->assertSame($quote->id, CrmMailThreadResource::linkedQuote($this->thread)->id);
        Livewire::test(ViewCrmMailThread::class, ['record' => $this->thread->id])
            ->assertActionHasUrl('mail_quote_handoff', CommercialDocumentResource::getUrl('view', ['record' => $quote]));
        $this->assertDatabaseCount('commercial_documents', 1);
        $this->assertDatabaseCount('commercial_contracts', 0);
        $this->assertDatabaseCount('crm_mail_messages', 2);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_numbered_comma_separated_offer_2001_prefills_both_rows_without_saving(): void
    {
        $lines = [
            '1. Термометр AFRISO BITh 63, 0–120 °C, арт. 63802, 1 шт. — 46,43 BYN.',
            '2. Механический терморегулятор Electrolux ETB-16, 16 А, с датчиком пола в комплекте, 1 шт. — 140,00 BYN.',
            'Итого: 186,43 BYN.',
        ];
        $names = [
            'Термометр AFRISO BITh 63, 0–120 °C, арт. 63802',
            'Механический терморегулятор Electrolux ETB-16, 16 А, с датчиком пола в комплекте',
        ];
        $message = $this->thread->messages()->where('direction', 'outgoing')->firstOrFail();
        $html = '<p>По вашему запросу предлагаем:</p><p>'.implode('</p><p>', $lines).'</p>'
            .'<blockquote><p>Старое предложение, 9 шт. — 999,00 BYN.</p></blockquote>';
        foreach ([null, $html] as $body) {
            $message->update(['text_body' => implode("\n", $lines), 'html_body' => $body]);
            $source = app(MailQuoteHandoff::class)->prepare($this->thread);
            $this->assertCount(2, $source['items']);
            $this->assertSame('BYN', $source['currency']);
            $page = Livewire::test(ViewCrmMailThread::class, ['record' => $this->thread->id])
                ->mountAction('mail_quote_handoff')->assertActionDataSet(['currency' => 'BYN', 'reviewed' => false]);
            $rows = collect($page->get('mountedActions.0.data.items'))->values();
            $this->assertSame($names, $rows->pluck('name')->all());
            $this->assertSame([1, 1], $rows->pluck('quantity')->map(fn ($v) => (int) $v)->all());
            $this->assertSame([46.43, 140.0], $rows->pluck('unit_price')->map(fn ($v) => (float) $v)->all());
            $this->assertEquals(186.43, round($rows->sum(fn ($row) => $row['quantity'] * $row['unit_price']), 2));
            foreach ($rows as $row) {
                $this->assertNull($row['product_id']);
                $this->assertNull($row['sku']);
                $this->assertNull($row['vat_rate']);
            }
            $page->call('unmountAction');
        }
        $this->assertDatabaseCount('commercial_documents', 0);
        $this->assertDatabaseCount('commercial_contracts', 0);
        $this->assertDatabaseCount('crm_mail_messages', 2);
        $this->assertSame($this->manager->id, $this->thread->fresh()->assigned_user_id);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_comma_format_requires_explicit_quantity_price_currency_and_new_text(): void
    {
        $message = $this->thread->messages()->where('direction', 'outgoing')->firstOrFail();
        foreach ([
            '1. Electrolux ETB-16, 16 А — 140,00 BYN.',
            '1. Electrolux ETB-16, 1 шт. — уточним BYN.',
            '1. Electrolux ETB-16, 1 шт. — 140,00.',
            "1. AFRISO 63802, 1 шт. — 46,43 BYN.\n2. Electrolux ETB-16, 1 шт. — 140,00 EUR.",
        ] as $body) {
            $message->update(['text_body' => $body, 'html_body' => null]);
            $this->assertSame([], app(MailQuoteHandoff::class)->prepare($this->thread)['items']);
        }
        $message->update(['html_body' => '<p>Спасибо за уточнение.</p><blockquote><p>1. Electrolux ETB-16, 1 шт. — 140,00 BYN.</p></blockquote>']);
        $this->assertSame([], app(MailQuoteHandoff::class)->prepare($this->thread)['items']);
        $this->assertDatabaseCount('commercial_documents', 0);
    }

    public static function contractDocumentTypes(): array
    {
        return [['quote'], ['invoice']];
    }

    #[DataProvider('contractDocumentTypes')]
    public function test_standard_contract_action_requires_review_and_generates_exact_saved_rows_only_after_explicit_action(string $type): void
    {
        $source = app(MailQuoteHandoff::class)->prepare($this->thread);
        $source['items'] = array_map(fn ($row) => array_replace($row, ['vat_rate' => 20]), $source['items']);
        app(MailQuoteHandoff::class)->stage($this->thread, $source + ['reviewed' => true], $type);
        Livewire::withQueryParams(['mail_thread' => $this->thread->id, 'mail_document_type' => $type])->test(CreateCommercialDocument::class)
            ->fillForm(['client_name' => 'Покупатель', 'client_company' => 'Тестовый покупатель', 'client_email' => 'buyer@example.test'])
            ->call('create')->assertHasNoFormErrors();
        $quote = CommercialDocument::sole();
        $view = Livewire::test(ViewCommercialDocument::class, ['record' => $quote->id])
            ->assertActionHasUrl('open_mail_thread', CrmMailThreadResource::getUrl('view', ['record' => $this->thread]))
            ->mountAction('create_contract');
        $this->assertDatabaseCount('commercial_contracts', 0);
        $view->callMountedAction()->assertHasActionErrors(['buyer_unp', 'buyer_position', 'buyer_authority_basis', 'buyer_iban', 'mail_contract_reviewed']);
        $this->assertDatabaseCount('commercial_contracts', 0);
        $view->call('unmountAction');
        $view->callAction('create_contract', data: [
            'contract_date' => today()->toDateString(), 'valid_until' => now()->endOfYear()->toDateString(),
            'buyer_name' => 'Тестовый покупатель', 'buyer_unp' => '190000001', 'buyer_address' => 'Тестовый адрес',
            'buyer_representative' => 'Тестовый подписант', 'buyer_position' => 'Директор', 'buyer_authority_basis' => 'Устава',
            'buyer_iban' => 'BY00TEST00000000000000000000', 'buyer_bank' => 'Тестовый банк', 'buyer_bic' => 'TESTBY2X',
            'purchase_purpose' => 'own_use', 'payment_type' => 'prepayment', 'prepayment_percent' => 100, 'payment_days' => 3,
            'delivery_method' => 'pickup', 'delivery_days' => 10, 'delivery_day_type' => 'working', 'delivery_start_event' => 'prepayment',
            'mail_contract_reviewed' => true,
        ])->assertHasNoActionErrors();
        $contract = CommercialContract::sole();
        $this->assertSame($quote->id, $contract->commercial_document_id);
        $data = app(CommercialContractGenerator::class)->data($contract);
        $this->assertSame(['AFRISO 63802', 'Electrolux ETB-16'], $data['document']->items->pluck('name')->all());
        $this->assertEquals(186.43, $data['document']->total);
        $this->assertSame([1.0, 1.0], $data['document']->items->pluck('quantity')->map(fn ($v) => (float) $v)->all());
        $this->assertSame([46.43, 140.0], $data['document']->items->pluck('unit_price')->map(fn ($v) => (float) $v)->all());
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($contract->generated_docx_path)));
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        foreach (['AFRISO 63802', 'Electrolux ETB-16', '46,43', '140,00', '186,43 BYN'] as $literal) {
            $this->assertStringContainsString($literal, $xml);
        }
        $this->assertDatabaseCount('commercial_documents', 1);
        $this->assertDatabaseCount('crm_mail_messages', 2);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_explicit_standard_invoice_keeps_rows_and_is_visible_from_its_source_thread_only(): void
    {
        $source = app(MailQuoteHandoff::class)->prepare($this->thread);
        $source['items'] = array_map(fn ($row) => array_replace($row, ['vat_rate' => 20]), $source['items']);
        app(MailQuoteHandoff::class)->stage($this->thread, $source + ['reviewed' => true]);
        Livewire::withQueryParams(['mail_thread' => $this->thread->id])->test(CreateCommercialDocument::class)
            ->fillForm(['client_name' => 'Покупатель', 'client_email' => 'buyer@example.test'])
            ->call('create')->assertHasNoFormErrors();
        $quote = CommercialDocument::sole();
        $this->assertDatabaseCount('commercial_documents', 1);
        Livewire::test(ViewCommercialDocument::class, ['record' => $quote->id])
            ->callAction('convert')->assertHasNoActionErrors();
        $invoice = CommercialDocument::where('type', 'invoice')->sole();
        $this->assertSame($quote->id, $invoice->source_document_id);
        $this->assertSame($invoice->id, app(MailQuoteHandoff::class)->linkedDocument($this->thread, 'invoice')->id);
        $this->assertEquals(186.43, $invoice->total);
        $this->assertSame(['AFRISO 63802', 'Electrolux ETB-16'], $invoice->items->pluck('name')->all());
        $this->assertSame([$invoice->id, $quote->id], app(MailQuoteHandoff::class)->linkedDocuments($this->thread)->pluck('id')->all());
        $other = CrmMailThread::create(['mailbox_id' => $this->thread->mailbox_id, 'thread_key' => 'other-invoice-source',
            'participant_email' => 'buyer@example.test', 'status' => 'new']);
        $this->assertCount(0, app(MailQuoteHandoff::class)->linkedDocuments($other));
        $this->assertDatabaseCount('commercial_contracts', 0);
        $this->assertDatabaseCount('crm_mail_messages', 2);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_confirmed_text_offer_can_go_directly_to_invoice_without_intermediate_quote_or_sending(): void
    {
        $this->thread->messages()->where('direction', 'outgoing')->firstOrFail()->update(['text_body' => "1. Термометр AFRISO BITh 63, 0–120 °C, арт. 63802, 1 шт. — 46,43 BYN.\n2. Механический терморегулятор Electrolux ETB-16, 16 А, с датчиком пола в комплекте, 1 шт. — 140,00 BYN.\nИтого: 186,43 BYN."]);
        $source = app(MailQuoteHandoff::class)->prepare($this->thread);
        $source['items'] = array_map(fn ($row) => array_replace($row, ['vat_rate' => 20]), $source['items']);
        $source['reviewed'] = true;
        Livewire::test(ViewCrmMailThread::class, ['record' => $this->thread->id])
            ->assertActionVisible('mail_quote_handoff')->assertActionVisible('mail_invoice_handoff')
            ->mountAction('mail_invoice_handoff')->assertActionDataSet(['currency' => 'BYN', 'reviewed' => false])
            ->setActionData($source)->callMountedAction()->assertHasNoActionErrors()
            ->assertRedirect(CommercialDocumentResource::getUrl('create', ['mail_thread' => $this->thread->id, 'mail_document_type' => 'invoice']));
        $this->assertDatabaseCount('commercial_documents', 0);
        $form = Livewire::withQueryParams(['mail_thread' => $this->thread->id, 'mail_document_type' => 'invoice'])
            ->test(CreateCommercialDocument::class)->assertSet('mailHandoffType', 'invoice')->assertSet('data.type', 'invoice');
        $this->assertSame([46.43, 140.0], collect($form->get('data.items'))->pluck('unit_price')->map(fn ($v) => (float) $v)->values()->all());
        $form->fillForm(['client_name' => 'Покупатель', 'client_company' => 'Тестовый покупатель', 'client_email' => 'buyer@example.test'])
            ->call('create')->assertHasNoFormErrors();
        $invoice = CommercialDocument::sole();
        $this->assertSame('invoice', $invoice->type);
        $this->assertSame('draft', $invoice->status);
        $this->assertSame($this->thread->id, $invoice->crm_mail_thread_id);
        $this->assertEquals(186.43, $invoice->total);
        $this->assertSame('BYN', $invoice->currency);
        $this->assertCount(2, $invoice->items);
        $this->assertSame([1.0, 1.0], $invoice->items->pluck('quantity')->map(fn ($v) => (float) $v)->all());
        $this->assertNull($invoice->source_document_id);
        $this->assertNull(app(MailQuoteHandoff::class)->linkedQuote($this->thread));
        Livewire::test(ViewCrmMailThread::class, ['record' => $this->thread->id])
            ->assertActionHasUrl('mail_invoice_handoff', CommercialDocumentResource::getUrl('view', ['record' => $invoice]));
        Livewire::withQueryParams(['mail_thread' => $this->thread->id, 'mail_document_type' => 'invoice'])
            ->test(CreateCommercialDocument::class)->assertRedirect(CommercialDocumentResource::getUrl('view', ['record' => $invoice]));
        Livewire::test(ViewCommercialDocument::class, ['record' => $invoice->id])->assertActionVisible('create_contract');
        $other = CrmMailThread::create(['mailbox_id' => $this->thread->mailbox_id, 'thread_key' => 'other-invoice-request', 'participant_email' => 'buyer@example.test', 'status' => 'new']);
        $this->assertNull(app(MailQuoteHandoff::class)->linkedDocument($other, 'invoice'));
        $this->assertDatabaseCount('commercial_documents', 1);
        $this->assertDatabaseCount('commercial_contracts', 0);
        $this->assertDatabaseCount('crm_mail_messages', 2);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_invoice_and_quote_tabs_cannot_consume_each_others_prefill_and_stale_invoice_save_cannot_duplicate(): void
    {
        $source = app(MailQuoteHandoff::class)->prepare($this->thread);
        $source['items'] = array_map(fn ($row) => array_replace($row, ['vat_rate' => 20]), $source['items']);
        app(MailQuoteHandoff::class)->stage($this->thread, $source + ['reviewed' => true], 'invoice');
        Livewire::withQueryParams(['mail_thread' => $this->thread->id])->test(CreateCommercialDocument::class)
            ->assertRedirect(CrmMailThreadResource::getUrl('view', ['record' => $this->thread]));
        $this->assertSame('invoice', session()->get('commercial_document_mail_handoff_type'));
        $form = Livewire::withQueryParams(['mail_thread' => $this->thread->id, 'mail_document_type' => 'invoice'])->test(CreateCommercialDocument::class);
        $existing = CommercialDocument::create(['type' => 'invoice', 'status' => 'draft', 'crm_mail_thread_id' => $this->thread->id, 'client_name' => 'Существующий счёт']);
        $form->fillForm(['client_name' => 'Покупатель', 'client_email' => 'buyer@example.test'])->call('create')->assertHasFormErrors();
        $this->assertDatabaseCount('commercial_documents', 1);
        $this->assertCount(0, $existing->fresh()->items);
    }

    public function test_two_tabs_cannot_consume_each_others_handoff(): void
    {
        $source = app(MailQuoteHandoff::class)->prepare($this->thread);
        app(MailQuoteHandoff::class)->stage($this->thread, $source + ['reviewed' => true]);
        $other = CrmMailThread::create(['mailbox_id' => $this->thread->mailbox_id, 'thread_key' => 'other-tab',
            'participant_email' => 'buyer@example.test', 'status' => 'new']);
        Livewire::withQueryParams(['mail_thread' => $other->id])->test(CreateCommercialDocument::class)
            ->assertRedirect(CrmMailThreadResource::getUrl('view', ['record' => $other]));
        $this->assertSame($this->thread->id, session()->get('commercial_document_mail_handoff_thread_id'));
        $this->assertDatabaseCount('commercial_documents', 0);
    }

    public function test_same_customer_other_request_is_not_opened_and_concurrent_save_cannot_duplicate_quote(): void
    {
        $other = CommercialDocument::create(['type' => 'quote', 'status' => 'draft', 'client_email' => 'buyer@example.test', 'client_name' => 'Другой запрос']);
        $this->assertNull(app(MailQuoteHandoff::class)->linkedQuote($this->thread));
        $source = app(MailQuoteHandoff::class)->prepare($this->thread);
        $source['reviewed'] = true;
        $source['items'] = array_map(fn ($row) => array_replace($row, ['vat_rate' => 20]), $source['items']);
        app(MailQuoteHandoff::class)->stage($this->thread, $source);
        $staleForm = Livewire::withQueryParams(['mail_thread' => $this->thread->id])->test(CreateCommercialDocument::class);
        $linked = CommercialDocument::create(['type' => 'quote', 'status' => 'draft', 'crm_mail_thread_id' => $this->thread->id, 'client_name' => 'КП этой темы']);
        $staleForm->fillForm(['client_name' => 'Покупатель', 'client_company' => 'Тестовый покупатель', 'client_email' => 'buyer@example.test'])
            ->call('create')->assertHasFormErrors();
        $this->assertDatabaseCount('commercial_documents', 2);
        $this->assertCount(0, $linked->fresh()->items);
        $this->assertSame($linked->id, app(MailQuoteHandoff::class)->linkedQuote($this->thread)->id);
        $this->assertNotSame($other->id, $linked->id);
    }

    public function test_existing_structured_invoice_prices_and_currency_are_copied_without_catalog_repricing(): void
    {
        $category = Category::create(['name' => 'Fixture', 'slug' => 'fixture-catalog', 'is_active' => true]);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Каталог с другой ценой', 'slug' => 'fixture-other-price', 'sku' => 'VERIFIED-1', 'price' => 999, 'currency' => 'BYN', 'unit' => 'шт.']);
        $invoice = CommercialDocument::create(['type' => 'invoice', 'status' => 'sent', 'crm_mail_thread_id' => $this->thread->id, 'currency' => 'EUR', 'client_name' => 'Покупатель']);
        $invoice->items()->create(['product_id' => $product->id, 'name' => 'Подтверждённая модель', 'sku' => 'VERIFIED-1', 'unit' => 'шт.', 'quantity' => 2, 'unit_price' => 9.75, 'vat_rate' => 0, 'discount_percent' => 0]);
        $source = app(MailQuoteHandoff::class)->prepare($this->thread);
        $this->assertSame('EUR', $source['currency']);
        $this->assertSame('VERIFIED-1', $source['items'][0]['sku']);
        $this->assertEquals(9.75, $source['items'][0]['unit_price']);
        app(MailQuoteHandoff::class)->stage($this->thread, $source + ['reviewed' => true]);
        $component = Livewire::withQueryParams(['mail_thread' => $this->thread->id])->test(CreateCommercialDocument::class);
        $this->assertSame('EUR', $component->get('data.currency'));
        $this->assertEquals(9.75, collect($component->get('data.items'))->first()['unit_price']);
        $key = array_key_first($component->get('data.items'));
        $component->set('data.items.'.$key.'.product_id', null)->set('data.items.'.$key.'.product_id', $product->id);
        $this->assertEquals(9.75, collect($component->get('data.items'))->first()['unit_price']);
        $this->assertDatabaseCount('commercial_documents', 1);
        $this->assertEquals(999, $product->fresh()->price);
    }

    public function test_mixed_or_missing_text_currency_and_invoice_adjustments_require_review(): void
    {
        $message = $this->thread->messages()->where('direction', 'outgoing')->firstOrFail();
        $message->update(['text_body' => "AFRISO 63802 × 1 шт. — 46,43 BYN\nElectrolux ETB-16 × 1 шт. — 140,00 EUR"]);
        $source = app(MailQuoteHandoff::class)->prepare($this->thread);
        $this->assertSame([], $source['items']);
        $this->assertNull($source['currency']);
        $message->update(['text_body' => 'AFRISO 63802 × 1 шт. — 46,43']);
        $this->assertSame([], app(MailQuoteHandoff::class)->prepare($this->thread)['items']);
        CommercialDocument::create(['type' => 'invoice', 'status' => 'sent', 'crm_mail_thread_id' => $this->thread->id, 'currency' => 'BYN', 'client_name' => 'Покупатель', 'discount_total' => 10]);
        $source = app(MailQuoteHandoff::class)->prepare($this->thread);
        $this->assertSame([], $source['items']);
        $this->assertStringContainsString('скидка', $source['source']);
    }

    public function test_missing_currency_or_review_requires_manual_input_and_private_mail_is_protected(): void
    {
        $source = app(MailQuoteHandoff::class)->prepare($this->thread);
        try {
            app(MailQuoteHandoff::class)->stage($this->thread, $source + ['reviewed' => false]);
            $this->fail('Review must be explicit.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reviewed', $e->errors());
        }
        $private = CrmMailbox::create(['name' => 'Private', 'email' => 'private@example.test', 'username' => 'fixture', 'is_enabled' => true]);
        $private->users()->attach(User::factory()->create(['role' => 'manager', 'is_active' => true]));
        $this->thread->update(['mailbox_id' => $private->id]);
        $this->expectException(HttpException::class);
        app(MailQuoteHandoff::class)->prepare($this->thread->fresh());
    }
}
