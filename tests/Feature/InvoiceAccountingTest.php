<?php

namespace Tests\Feature;

use App\Filament\Resources\CommercialDocuments\CommercialDocumentResource;
use App\Filament\Resources\CommercialDocuments\Pages\EditCommercialDocument;
use App\Filament\Resources\CommercialDocuments\Pages\ListCommercialDocuments;
use App\Filament\Resources\CommercialDocuments\Pages\ViewCommercialDocument;
use App\Models\CommercialDocument;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\OneCItem;
use App\Models\OneCOrderProfile;
use App\Models\OneCReference;
use App\Models\Order;
use App\Models\User;
use App\Services\CommercialDocuments\CommercialDocumentPdf;
use App\Services\CommercialDocuments\CommercialDocumentReadiness;
use App\Services\CommercialDocuments\InvoiceAccounting;
use App\Services\CommercialDocuments\InvoiceCalculator;
use App\Services\CommercialDocuments\InvoiceMargin;
use App\Services\Integrations\OneCBridge\DocumentStatusTaskHandler;
use App\Services\Integrations\OneCBridge\ExistingInvoice;
use App\Services\Integrations\OneCBridge\InvoiceAvailability;
use App\Services\Integrations\OneCBridge\InvoiceLookup;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use App\Services\Integrations\OneCBridge\OneCInvoiceExport;
use App\Services\Integrations\OneCBridge\OneCInvoiceSync;
use App\Services\Integrations\OneCBridge\OneCOrderExport;
use App\Services\Integrations\OneCBridge\OneCOrderProfiles;
use DomainException;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class InvoiceAccountingTest extends TestCase
{
    use RefreshDatabase;

    private function invoice(): CommercialDocument
    {
        $invoice = CommercialDocument::create(['type' => 'invoice', 'status' => 'draft', 'currency' => 'BYN', 'client_name' => 'Тестовый покупатель']);
        foreach ([['Ниппель', 10, '13.60'], ['Кран', 4, '198.13'], ['Бак', 1, '1185.00'], ['Труба (6 шт.)', 6, '86.42']] as [$name, $qty, $price]) {
            $invoice->items()->create(['name' => $name, 'unit' => 'шт', 'quantity' => $qty, 'unit_price' => $price, 'vat_rate' => 20, 'discount_percent' => 0]);
        }

        return $invoice->fresh('items');
    }

    private function calculate(CommercialDocument $invoice, User $user): CommercialDocument
    {
        $rows = app(InvoiceAccounting::class)->defaults($invoice);
        $rows[3]['accounting_quantity'] = '0.176';
        $rows[3]['accounting_unit'] = 'т';
        $rows[3]['net_unit_price'] = '2456.02';

        return app(InvoiceAccounting::class)->save($invoice, $rows, $user);
    }

    public function test_excel_reference_and_legacy_pdf_difference_are_reproduced_exactly(): void
    {
        $invoice = $this->invoice();
        $this->assertSame('2632.04', $invoice->total);
        $user = User::factory()->create(['role' => 'admin']);
        $calculated = $this->calculate($invoice, $user);
        $this->assertSame('2193.50', $calculated->net_total);
        $this->assertSame('438.70', $calculated->vat_total);
        $this->assertSame('2632.20', $calculated->total);
        $this->assertSame(['135.96', '792.53', '1185.00', '518.71'], $calculated->items->pluck('line_total')->all());
        $this->assertSame(['22.66', '132.09', '197.50', '86.45'], $calculated->items->pluck('vat_amount')->all());
        $this->assertSame('6.000', $calculated->items[3]->quantity);
        $this->assertSame('0.176', $calculated->items[3]->accounting_quantity);
        $this->assertSame('шт', $calculated->items[3]->unit);
        $calculated->recalculate();
        $this->assertSame('2632.20', $calculated->fresh()->total);
        $this->assertNotEmpty(app(CommercialDocumentPdf::class)->render($calculated));
        $html = $this->pdfHtml($calculated);
        foreach (['2 632,20', '438,70', '432,26', '86,45', '2 456,02', '0,176', 'Цена без НДС'] as $value) {
            $this->assertStringContainsString($value, $html);
        }
    }

    public function test_decimal_rounding_line_vat_discount_and_mixed_rates(): void
    {
        $calculator = app(InvoiceCalculator::class);
        $half = $calculator->line('0.005', '1.00', '20');
        $this->assertSame('0.01', $half['net_total']);
        $discount = $calculator->line('3', '10.05', '20', '10');
        $this->assertSame('27.14', $discount['net_total']);
        $this->assertSame('5.43', $discount['vat_amount']);
        $lines = [$calculator->line(1, '0.03', 20), $calculator->line(1, '0.03', 20), $calculator->line(1, '10.00', 0)];
        $this->assertSame('0.02', $calculator->totals($lines)['vat_total']);
        $this->assertSame('10.08', $calculator->totals($lines)['total']);
    }

    public function test_invoice_readiness_uses_reviewed_net_price_for_a_free_line(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $invoice = CommercialDocument::create(['type' => 'invoice', 'status' => 'draft', 'currency' => 'BYN']);
        $invoice->items()->create(['name' => 'Свободная строка', 'unit' => 'шт', 'quantity' => 1, 'unit_price' => 0, 'vat_rate' => 20, 'discount_percent' => 0]);
        $rows = app(InvoiceAccounting::class)->defaults($invoice);
        $rows[0]['net_unit_price'] = '10.00';
        $invoice = app(InvoiceAccounting::class)->save($invoice, $rows, $user);
        $issues = app(CommercialDocumentReadiness::class)->issues($invoice);
        $this->assertNotContains('есть позиции без количества или цены', $issues);
        $this->assertSame('12.00', $invoice->total);
    }

    public function test_sent_history_cannot_be_recalculated_and_old_quotes_stay_gross(): void
    {
        $invoice = $this->invoice();
        $invoice->update(['status' => 'sent', 'sent_at' => now()]);
        $this->assertFalse(app(InvoiceAccounting::class)->editable($invoice));
        try {
            $this->calculate($invoice, User::factory()->create());
            $this->fail('A sent invoice must stay unchanged.');
        } catch (DomainException) {
            $this->assertNull($invoice->fresh()->calculation_method);
            $this->assertSame('2632.04', $invoice->fresh()->total);
        }
    }

    public function test_missing_duplicate_rows_and_global_adjustments_are_rejected_atomically(): void
    {
        $invoice = $this->invoice();
        $user = User::factory()->create();
        $rows = app(InvoiceAccounting::class)->defaults($invoice);
        foreach ([array_slice($rows, 0, 3), [$rows[0], $rows[0], $rows[2], $rows[3]]] as $invalid) {
            try {
                app(InvoiceAccounting::class)->save($invoice, $invalid, $user);
                $this->fail('Invalid invoice composition.');
            } catch (DomainException) {
                $this->assertNull($invoice->fresh()->calculation_method);
            }
        }
        $invoice->update(['discount_total' => 1]);
        $this->expectException(DomainException::class);
        app(InvoiceAccounting::class)->save($invoice, $rows, $user);
    }

    private function profile(): OneCOrderProfile
    {
        OneCReference::firstOrCreate(['kind' => 'currency', 'ref_key' => '00000000-0000-4000-8000-000000000006'], ['description' => 'BYN', 'code' => '933']);
        $keys = [];
        foreach (['Организация', 'Партнер', 'Контрагент', 'Склад', 'Соглашение', 'Валюта'] as $i => $name) {
            $keys[$name.'_Key'] = sprintf('00000000-0000-4000-8000-%012d', $i + 1);
        }

        return OneCOrderProfile::create(['name' => 'Тестовая схема', 'document' => 'invoice', 'customer_mode' => 'retail', 'is_active' => true,
            'header' => [...$keys, 'ЦенаВключаетНДС' => true, 'Статус' => 'КОбеспечению'],
            'row_defaults' => ['СтавкаНДС_Key' => '00000000-0000-4000-8000-000000000030'],
            'meta' => ['invoice_seller_unp' => (string) config('legal.commercial_documents.unp'), 'keys' => [...array_keys($keys), 'НомерПоДаннымКлиента', 'ЦенаВключаетНДС', 'Статус', 'Автор', 'Автор_Type', 'ЭтоЗаказКакСчет', 'СпособДоставки'],
                'row_keys' => ['Упаковка_Key', 'ПроцентРучнойСкидки', 'СуммаРучнойСкидки']],
        ]);
    }

    private function mappings(CommercialDocument $invoice, User $user): void
    {
        OneCReference::create(['kind' => 'user', 'ref_key' => $user->onec_user_key, 'description' => $user->name]);
        OneCReference::create(['kind' => 'vat_rate', 'ref_key' => '00000000-0000-4000-8000-000000000030', 'description' => '20%']);
        $source = IntegrationSource::updateOrCreate(['code' => 'onec'], ['name' => '1C']);
        foreach ($invoice->items as $i => $item) {
            $key = sprintf('00000000-0000-4000-8000-%012d', 100 + $i);
            $unitKey = sprintf('00000000-0000-4000-8000-%012d', 200 + $i);
            OneCReference::create(['kind' => 'unit', 'ref_key' => $unitKey, 'description' => $item->accounting_unit]);
            OneCItem::create(['ref_key' => $key, 'description' => $item->name, 'unit_key' => $unitKey]);
            $mapping = IntegrationProduct::create(['integration_source_id' => $source->id, 'external_id' => $key, 'name' => $item->name]);
            $item->forceFill(['onec_integration_product_id' => $mapping->id])->saveQuietly();
        }
    }

    public function test_export_uses_exact_invoice_prices_units_and_totals_with_one_frozen_task(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'onec_user_key' => '00000000-0000-4000-8000-000000000099']);
        $invoice = $this->calculate($this->invoice(), $user);
        $this->mappings($invoice, $user);
        $profile = $this->profile();
        $profile->update(['meta' => [...$profile->meta, 'keys' => [...$profile->meta['keys'], 'Согласован', 'ДатаСогласования']]]);
        $export = app(OneCInvoiceExport::class);
        $preview = $export->preview($invoice->fresh('items'), $profile->id, $user);
        $body = $preview['body'];
        $this->assertFalse($body['ЦенаВключаетНДС']);
        $this->assertFalse($body['Posted']);
        $this->assertFalse($body['ЭтоЗаказКакСчет']);
        $this->assertSame('КОбеспечению', $body['Статус']);
        $this->assertSame('Самовывоз', $body['СпособДоставки']);
        foreach ($body['Товары'] as $row) {
            $this->assertSame('00000000-0000-0000-0000-000000000000', $row['Упаковка_Key']);
            $this->assertSame($row['Количество'], $row['КоличествоУпаковок']);
        }
        $this->assertSame(2632.20, $body['СуммаДокумента']);
        $this->assertSame(0.176, $body['Товары'][3]['Количество']);
        $this->assertSame(2456.02, $body['Товары'][3]['Цена']);
        $this->assertSame(432.26, $body['Товары'][3]['Сумма']);
        $this->assertSame(86.45, $body['Товары'][3]['СуммаНДС']);
        $this->assertSame(518.71, $body['Товары'][3]['СуммаСНДС']);
        $this->assertSame($user->onec_user_key, $body['Автор']);
        $task = $export->enqueue($invoice, $profile->id, $user);
        $this->assertSame('onec_order', $task->type);
        $this->assertTrue($task->payload['live_supply']);
        $this->assertNull(app(OneCAgentTasks::class)->claimNext(['onec_order'], 10));
        $this->assertFalse(app(InvoiceAccounting::class)->editable($invoice));
        $this->assertNull(app(OneCAgentTasks::class)->claimNext(['onec_order'], 27));
        $claimed = app(OneCAgentTasks::class)->claimNext(['onec_order'], 28);
        $this->assertSame($task->id, $claimed->id);
        $wire = app(OneCAgentTasks::class)->handler($task->type)->lines($claimed);
        $this->assertContains('supply|live', $wire);
        $this->assertContains('mode|number-then-agree', $wire);
        $this->assertNotContains('mode|load', $wire);
        $this->assertTrue($task->payload['body']['Согласован']);
        $this->assertSame($task->payload['body']['Date'], $task->payload['body']['ДатаСогласования']);
        $this->assertStringContainsString('find|', implode("\n", $wire));
        app(OneCAgentTasks::class)->finish($claimed, ['ok' => true, 'data' => [
            'document_key' => '00000000-0000-4000-8000-000000000999', 'document_number' => 'TEST-2503',
        ]]);
        $this->assertSame('TEST-2503', $invoice->fresh()->onec_invoice_number);
        $this->expectException(DomainException::class);
        $export->enqueue($invoice->fresh(), $profile->id, $user);
    }

    public function test_export_rejects_unconfirmed_units_instead_of_guessing_conversion(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'onec_user_key' => '00000000-0000-4000-8000-000000000099']);
        $invoice = $this->calculate($this->invoice(), $user);
        $this->mappings($invoice, $user);
        $invoice->items[3]->forceFill(['accounting_unit' => 'шт'])->saveQuietly();
        $this->expectExceptionMessage('не подтверждена');
        app(OneCInvoiceExport::class)->preview($invoice->fresh('items'), $this->profile()->id, $user);
    }

    public function test_manager_can_review_and_save_accounting_from_invoice_page(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        $invoice = $this->invoice();
        Livewire::test(ViewCommercialDocument::class, ['record' => $invoice->id])
            ->assertActionVisible('invoice_accounting')
            ->mountAction('invoice_accounting')->assertActionMounted('invoice_accounting')
            ->callMountedAction(['rows' => app(InvoiceAccounting::class)->defaults($invoice)])
            ->assertHasNoActionErrors();
        $this->assertSame(InvoiceCalculator::METHOD, $invoice->fresh()->calculation_method);
        $this->assertTrue(CommercialDocumentResource::canEdit($invoice->fresh()));
    }

    public function test_draft_linked_to_1c_hides_edit_button_instead_of_leading_to_403(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        $invoice = $this->calculate($this->invoice(), $user);
        Livewire::test(ViewCommercialDocument::class, ['record' => $invoice->id])->assertActionVisible('edit');

        $invoice->forceFill(['onec_invoice_guid' => (string) Str::uuid()])->saveQuietly();
        Livewire::test(ViewCommercialDocument::class, ['record' => $invoice->id])->assertActionHidden('edit');
        $this->assertFalse(CommercialDocumentResource::canEdit($invoice));
        $params = ['action' => 'invoice_terms', 'actionContext' => ['schemaComponent' => 'infolist.invoiceSummary']];
        $this->get(CommercialDocumentResource::getUrl('edit', ['record' => $invoice]))
            ->assertRedirect(CommercialDocumentResource::getUrl('view', ['record' => $invoice] + $params));
        Livewire::withQueryParams($params)->test(ViewCommercialDocument::class, ['record' => $invoice->id])
            ->call('mountDefaultActions')
            ->assertSet('mountedActions.0.name', 'invoice_terms')
            ->assertSet('mountedActions.0.context.schemaComponent', 'infolist.invoiceSummary');
        $before = $invoice->fresh()->only(['total', 'vat_total', 'net_total', 'onec_invoice_guid', 'calculation_method']);
        Livewire::test(ListCommercialDocuments::class)->set('activeTab', 'invoices')
            ->assertTableActionHidden('edit', $invoice)
            ->assertTableActionHidden('delete', $invoice)
            ->assertTableActionVisible('invoice_terms', $invoice)
            ->callTableAction('invoice_terms', $invoice, ['payment_terms' => 'Предоплата', 'delivery_terms' => '5 дней', 'notes' => 'По договору', 'delivery_to_client' => true, 'total' => 1])
            ->assertHasNoTableActionErrors();
        $this->assertSame('Предоплата', $invoice->refresh()->payment_terms);
        $this->assertSame($before, $invoice->only(array_keys($before)));
        Livewire::test(ViewCommercialDocument::class, ['record' => $invoice->id])
            ->assertSee('Изменить условия')->assertSee('Предоплата')
            ->callAction(TestAction::make('invoice_terms')->schemaComponent('invoiceSummary', 'infolist'), [
                'payment_terms' => 'Оплата по факту', 'delivery_terms' => 'Три дня', 'delivery_to_client' => false, 'notes' => 'Проверка условий',
            ])->assertHasNoActionErrors();
        $html = $this->pdfHtml($invoice->refresh());
        $this->assertStringContainsString('Оплата по факту', $html);
        $this->assertStringContainsString('Три дня', $html);
        $this->assertDatabaseCount('onec_agent_tasks', 0);
    }

    public function test_editing_a_calculated_draft_resets_the_calculation_instead_of_forbidding_it(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        $invoice = $this->calculate($this->invoice(), $user);
        $this->assertSame(InvoiceCalculator::METHOD, $invoice->calculation_method);

        $this->get(CommercialDocumentResource::getUrl('edit', ['record' => $invoice]))->assertOk();
        Livewire::test(EditCommercialDocument::class, ['record' => $invoice->id])
            ->fillForm(['payment_terms' => '100% предоплата', 'delivery_terms' => '3 дня'])
            ->call('save')->assertHasNoFormErrors();

        $invoice = $invoice->fresh('items');
        $this->assertNull($invoice->calculation_method);
        $this->assertNull($invoice->vat_total);
        $this->assertTrue($invoice->items->every(fn ($item) => $item->net_unit_price === null && $item->accounting_quantity === null));
        $this->assertSame('2632.04', $invoice->total);
    }

    public function test_number_repair_only_targets_the_linked_draft_and_never_issues_create(): void
    {
        $invoice = $this->invoice();
        $key = fake()->uuid();
        $invoice->forceFill(['onec_invoice_guid' => $key, 'onec_invoice_number' => '           '])->save();
        $tasks = app(OneCAgentTasks::class);
        $task = $tasks->enqueue('onec_order', $invoice, 'Номер', null, ['invoice' => true, 'number_only' => $key]);
        $this->assertNull($tasks->claimNext(['onec_order'], 27));
        $claimed = $tasks->claimNext(['onec_order'], 28);
        $this->assertSame($task->id, $claimed->id);
        $this->assertSame(['number-only|'.$key.'|kotlov-invoice-'.$invoice->id.'|'.$invoice->fresh()->total], $tasks->handler('onec_order')->lines($claimed));
        $tasks->finish($claimed, ['ok' => true, 'data' => ['document_key' => $key, 'document_number' => '00УТ-123456']]);
        $this->assertSame('00УТ-123456', $invoice->fresh()->onec_invoice_number);
        $this->assertSame($key, $invoice->fresh()->onec_invoice_guid);
    }

    public function test_failed_export_retries_the_frozen_body_and_cannot_be_recalculated(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'onec_user_key' => '00000000-0000-4000-8000-000000000099']);
        $invoice = $this->calculate($this->invoice(), $user);
        $this->mappings($invoice, $user);
        $profile = $this->profile();
        $task = app(OneCInvoiceExport::class)->enqueue($invoice, $profile->id, $user);
        $tasks = app(OneCAgentTasks::class);
        // MySQL JSON normalizes object order and numeric representation on the first write.
        $frozenBody = $task->fresh()->payload['body'];
        $claimed = $tasks->claimNext(['onec_order'], 28);
        $tasks->finish($claimed, ['ok' => false, 'error' => 'Ошибка тестового соединения']);
        $this->assertFalse(app(InvoiceAccounting::class)->editable($invoice));
        $tasks->retry($task->fresh());
        $this->assertSame($frozenBody, $task->fresh()->payload['body']);
        $this->expectException(DomainException::class);
        app(OneCInvoiceExport::class)->enqueue($invoice, $profile->id, $user);
    }

    public function test_invoice_fallback_is_scoped_to_missing_manager_and_preserves_author(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true, 'onec_user_key' => '00000000-0000-4000-8000-000000000099']);
        $manager = User::factory()->create(['name' => 'Нет Соответствия']);
        $invoice = $this->calculate($this->invoice(), $user);
        $invoice->setRelation('manager', $manager);
        $this->mappings($invoice, $user);
        $profile = $this->profile();
        $key = '00000000-0000-4000-8000-000000000098';
        OneCReference::create(['kind' => 'user', 'description' => 'Другой Менеджер', 'ref_key' => $key, 'deletion_mark' => false, 'is_folder' => false]);
        $profile->update(['meta' => array_merge($profile->meta, ['invoice_manager_fallbacks' => [$manager->id => $key]])]);
        $service = app(OneCInvoiceExport::class);
        $this->assertSame($key, $service->preview($invoice, $profile->id, $user)['body']['Менеджер_Key']);
        $manager->onec_user_key = $user->onec_user_key;
        $this->assertSame($user->onec_user_key, $service->preview($invoice, $profile->id, $user)['body']['Менеджер_Key']);
        $manager->onec_user_key = null;
        $this->expectException(DomainException::class);
        $service->preview($invoice, $profile->id, $manager);
    }

    public function test_print_sums_vat_per_line_without_changing_the_paid_invoice(): void
    {
        $invoice = CommercialDocument::create(['type' => 'invoice', 'status' => 'draft', 'currency' => 'BYN']);
        foreach (['1.04', '1.04', '1.04'] as $price) {
            $invoice->items()->create(['name' => 'Кран', 'quantity' => 1, 'unit' => 'шт', 'unit_price' => $price, 'vat_rate' => 20, 'discount_percent' => 0]);
        }
        $invoice = $invoice->fresh('items');
        $invoice->forceFill(['status' => 'paid']);
        $pdf = app(CommercialDocumentPdf::class);
        $print = $pdf->forPrint($invoice);
        $this->assertSame('0.51', $print->vat_total);
        $this->assertSame('3.12', $print->total);
        $this->assertStringContainsString('0,51 BYN', $this->pdfHtml($print));
        $this->assertNull($invoice->calculation_method);
        $invoice->total = '3.13';
        $this->assertSame($invoice, $pdf->forPrint($invoice));
    }

    public function test_sent_invoice_suggests_only_unique_cards_and_exports_exact_total_without_rewriting_history(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true, 'onec_user_key' => '00000000-0000-4000-8000-000000000099']);
        $this->actingAs($user);
        $invoice = CommercialDocument::create(['type' => 'invoice', 'status' => 'draft', 'currency' => 'BYN', 'client_name' => 'Покупатель']);
        foreach ([[2, '69.32'], [10, '1.04']] as $i => [$qty, $price]) {
            $invoice->items()->create(['name' => 'Кран '.$i, 'sku' => 'BEREG-0008346'.$i, 'unit' => 'шт', 'quantity' => $qty, 'unit_price' => $price, 'vat_rate' => 20, 'discount_percent' => 0]);
        }
        $invoice = $invoice->fresh('items');
        $invoice->forceFill(['status' => 'sent'])->saveQuietly();
        $export = app(OneCInvoiceExport::class);
        try {
            $export->accountingCopy($invoice);
            $this->fail('Mismatch must block export');
        } catch (DomainException $e) {
            $this->assertStringContainsString('149.09', $e->getMessage());
        }
        $first = $invoice->items->first();
        $first->forceFill(['net_unit_price' => '57.75'])->saveQuietly();
        foreach ($invoice->items as $item) {
            $item->accounting_unit = 'шт';
        }
        $this->mappings($invoice, $user);
        $row = IntegrationProduct::findOrFail($first->onec_integration_product_id);
        $row->update(['name' => 'Кран (00083460)']);
        $first->refresh()->forceFill(['onec_integration_product_id' => null])->saveQuietly();
        $invoice = $invoice->fresh('items');
        $profile = $this->profile();
        $print = app(CommercialDocumentPdf::class)->forPrint($invoice);
        $this->assertSame('149.04', $print->total);
        $this->assertSame('24.84', $print->vat_total);
        $this->assertStringContainsString('НДС по строкам', $this->pdfHtml($print));
        $this->assertSame('138.64', $invoice->items->first()->line_total);
        $this->assertSame([$first->id => $row->id], $export->suggestions($invoice));
        $this->assertSame('149.04', $export->preview($invoice, $profile->id, $user, null, $export->suggestions($invoice))['total']);
        $page = Livewire::test(ViewCommercialDocument::class, ['record' => $invoice->id])
            ->assertActionVisible('invoice_export')->mountAction('invoice_export')->assertActionMounted('invoice_export');
        $this->assertDatabaseCount('onec_agent_tasks', 0);
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertDatabaseCount('onec_agent_tasks', 1);
        $this->assertSame('149.04', $invoice->fresh()->total);
        $this->assertSame('138.64', $first->fresh()->line_total);
        $this->assertNull($invoice->fresh()->calculation_method);
        $this->assertDatabaseCount('orders', 0);
        $first->fresh()->forceFill(['name' => 'Насос TOP-Z25/6  DM PN6/10 WILO', 'sku' => null])->saveQuietly();
        $row->update(['name' => 'Насос TOP-Z25/6 DM PN6/10 WILO']);
        $invoice = $invoice->fresh('items');
        $this->assertSame([$first->id => $row->id], $export->suggestions($invoice));
        $row->replicate()->forceFill(['external_id' => 'another'])->save();
        $this->assertSame([], $export->suggestions($invoice));
    }

    public function test_manager_can_open_export_preview_and_explicitly_queue_invoice(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true, 'onec_user_key' => '00000000-0000-4000-8000-000000000099']);
        $this->actingAs($user);
        $invoice = $this->calculate($this->invoice(), $user);
        $this->mappings($invoice, $user);
        $profile = $this->profile();
        Livewire::test(ViewCommercialDocument::class, ['record' => $invoice->id])
            ->assertActionVisible('invoice_export')->mountAction('invoice_export')
            ->fillForm(['profile_id' => $profile->id])
            ->callMountedAction(['profile_id' => $profile->id])->assertHasNoActionErrors();
        $this->assertDatabaseCount('onec_agent_tasks', 1);
    }

    public function test_only_verified_legacy_base_packages_match_an_empty_package_without_rewriting_the_snapshot(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'onec_user_key' => '00000000-0000-4000-8000-000000000099']);
        $invoice = $this->calculate($this->invoice(), $user);
        $this->mappings($invoice, $user);
        $expected = app(OneCInvoiceExport::class)->preview($invoice->fresh('items'), $this->profile()->id, $user)['body'];
        $guid = '00000000-0000-4000-8000-000000000999';
        $row = [...$expected, 'Ref_Key' => $guid];
        $units = OneCItem::pluck('unit_key', 'ref_key');
        foreach ($expected['Товары'] as $i => $line) {
            $expected['Товары'][$i]['Упаковка_Key'] = $units[$line['Номенклатура_Key']];
        }
        $invoice->forceFill(['onec_invoice_guid' => $guid, 'onec_invoice_state' => ['expected' => $expected]])->saveQuietly();
        $sync = app(OneCInvoiceSync::class);
        $time = now();
        $check = function (array $actual, bool $matches) use ($sync, $invoice, $time): void {
            $this->assertTrue($sync->apply($actual, $time->addSecond()));
            $this->assertSame($matches, $invoice->fresh()->onec_invoice_state['matches']);
        };
        $check($row, true);
        $this->assertSame($expected['Товары'][0]['Упаковка_Key'], $invoice->fresh()->onec_invoice_state['expected']['Товары'][0]['Упаковка_Key']);
        foreach (['КоличествоУпаковок' => 2, 'ЕдиницаИзмерения_Key' => 'other', 'Упаковка_Key' => 'other',
            'Количество' => 99, 'Цена' => 999, 'СуммаНДС' => 0, 'Характеристика_Key' => 'other'] as $field => $value) {
            $changed = $row;
            $changed['Товары'][0][$field] = $value;
            $check($changed, false);
        }
        $missing = $row;
        unset($missing['Товары'][0]['Упаковка_Key']);
        $check($missing, false);
        OneCItem::where('ref_key', $row['Товары'][0]['Номенклатура_Key'])->update(['unit_key' => $expected['Товары'][1]['Упаковка_Key']]);
        $check($row, false);
    }

    public function test_invoice_stock_check_is_read_only_and_respects_shared_stock_and_register_stage(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['role' => 'admin', 'onec_user_key' => '00000000-0000-4000-8000-000000000099']);
        $invoice = $this->calculate($this->invoice(), $user);
        $this->mappings($invoice, $user);
        $expected = app(OneCInvoiceExport::class)->preview($invoice->fresh('items'), $this->profile()->id, $user)['body'];
        $id = (string) Str::uuid();
        $invoice->forceFill(['onec_invoice_guid' => $id, 'onec_invoice_state' => ['expected' => $expected]])->saveQuietly();
        $sync = app(OneCInvoiceSync::class);
        $task = $sync->enqueue($invoice, $user);
        $tasks = app(OneCAgentTasks::class);
        $this->assertSame($task->id, $tasks->claimNext(['doc_status'], 26)->id);
        $this->assertArrayHasKey('availability_stock_0', $task->payload['queries']);
        foreach ($tasks->handler($task->type)->lines($task) as $command) {
            $this->assertStringStartsWith('get|', $command);
        }
        $row = [...$expected, 'Ref_Key' => $id, 'Number' => '2508', 'Posted' => false, 'Согласован' => true];
        $stock = [];
        foreach ($row['Товары'] as $i => $line) {
            $row['Товары'][$i]['ВариантОбеспечения'] = 'Отгрузить';
            $stock[] = [...$line, 'КОтгрузкеBalance' => 0, 'ВНаличииBalance' => $line['Количество']];
        }
        $answers = ['invoices_1' => [$row], 'invoice_states_1' => [], 'availability_stock_0' => $stock, 'availability_holds_0' => []];
        foreach ($answers as $part => $rows) {
            app(ODataReadTaskHandler::class)->storePart($task, $part, 200, json_encode(['value' => $rows]));
        }
        $tasks->finish($task->fresh(), ['ok' => true]);
        $service = app(InvoiceAccounting::class);
        $this->assertStringContainsString('Готов к отгрузке', $service->exportStatus($invoice->fresh()));
        $this->assertSame('success', $service->shipmentColor($invoice->fresh()));
        $peer = [...$row, 'Ref_Key' => 'peer', 'Number' => '2509'];
        $this->assertSame([$id => 4, 'peer' => 0], InvoiceAvailability::coverage([$peer, $row], $stock, []));
        $holds = [[...$stock[0], 'ВРезервеBalance' => 1]];
        $this->assertSame(3, InvoiceAvailability::coverage([$row], $stock, $holds)[$id]);
        $this->travel(4)->hours();
        $this->assertStringContainsString('Проверить остатки', $service->exportStatus($invoice->fresh()));
        $sync->apply($row, now(), [], 3);
        $this->assertStringContainsString('Ожидается обеспечение', $service->exportStatus($invoice->fresh()));
        $this->assertSame('warning', $service->shipmentColor($invoice->fresh()));
        $sync->apply([...$row, 'Posted' => true], now()->addSecond(), [['Заказ' => $id, 'Состояние' => 'ВПроцессеОтгрузки']]);
        $this->assertSame('info', $service->shipmentColor($invoice->fresh()));
        $this->assertStringContainsString('В процессе отгрузки', $service->exportStatus($invoice->fresh()));
    }

    public function test_bridge_reads_back_posting_and_detects_price_changes_without_rewriting_invoice(): void
    {
        Storage::fake('local');
        $user = User::factory()->create(['role' => 'admin', 'onec_user_key' => '00000000-0000-4000-8000-000000000099']);
        $invoice = $this->calculate($this->invoice(), $user);
        $this->mappings($invoice, $user);
        $profile = $this->profile();
        $task = app(OneCInvoiceExport::class)->enqueue($invoice, $profile->id, $user);
        $tasks = app(OneCAgentTasks::class);
        $this->assertNotContains('mode|load', $tasks->handler($task->type)->lines($task));
        $claimed = $tasks->claimNext(['onec_order'], 28);
        $guid = '00000000-0000-4000-8000-000000000999';
        $tasks->finish($claimed, ['ok' => true, 'data' => ['document_key' => $guid, 'document_number' => 'TEST-2503']]);
        $check = $tasks->claimNext(['doc_status'], 21);
        $this->assertNotNull($check);
        $row = [...$task->payload['body'], 'Ref_Key' => $guid, 'Number' => 'TEST-2503', 'Posted' => true, 'DeletionMark' => false];
        $raw = json_encode(['value' => [$row]], JSON_UNESCAPED_UNICODE);
        Storage::disk('local')->put(ODataReadTaskHandler::file($check, 'invoices_1'), $raw);
        $check->forceFill(['payload' => [...$check->payload, 'parts' => ['invoices_1' => ['code' => 200, 'bytes' => strlen($raw)]]]])->save();
        $tasks->finish($check, ['ok' => true]);
        $this->assertTrue($invoice->fresh()->onec_invoice_state['matches']);
        $this->assertTrue($invoice->fresh()->onec_invoice_state['posted']);
        $this->assertStringContainsString('Ожидается обеспечение (4)', app(InvoiceAccounting::class)->reconciliationStatus($invoice->fresh()));
        $periodic = app(DocumentStatusTaskHandler::class)->enqueueCheck(null);
        $this->assertArrayHasKey('invoices_1', $periodic->payload['queries']);
        $sync = app(OneCInvoiceSync::class);
        $draft = [...$row, 'Posted' => false, 'Согласован' => false, 'ДатаСогласования' => '2026-12-17T00:00:00'];
        $sync->apply($draft, now()->addSeconds(5));
        $this->assertTrue($invoice->fresh()->onec_invoice_state['matches']);
        $this->assertFalse($invoice->fresh()->onec_invoice_state['agreed']);
        $this->assertStringContainsString('К обеспечению · согласование не подтверждено в 1С', app(InvoiceAccounting::class)->exportStatus($invoice->fresh()));
        $sync->apply([...$draft, 'Согласован' => true], now()->addSeconds(10));
        $this->assertStringContainsString('согласован в 1С', app(InvoiceAccounting::class)->exportStatus($invoice->fresh()));
        $changed = $row;
        $changed['Договор_Key'] = '00000000-0000-4000-8000-000000000123';
        $changed['Товары'][0]['Цена'] = 999;
        $state = $invoice->fresh()->onec_invoice_state;
        $state['expected'] = $row;
        $state['expected']['Договор_Key'] = '00000000-0000-4000-8000-000000000321';
        $invoice->forceFill(['onec_invoice_state' => $state])->saveQuietly();
        $sync->apply($changed, now()->addSeconds(15));
        $this->assertSame('Расхождение · Договор +1', app(InvoiceAccounting::class)->shipmentSummary($invoice->fresh()));
        $this->assertStringContainsString('Строка 1 · Цена', app(InvoiceAccounting::class)->reconciliationStatus($invoice->fresh()));
        $row = $state['expected'];
        $sync->apply($row, now()->addSeconds(20));
        $this->assertSame([], $invoice->fresh()->onec_invoice_state['differences']);
        $this->assertTrue($invoice->fresh()->onec_invoice_state['matches']);
        unset($row['Согласован']);
        $row['Товары'][0]['Цена'] = 999;
        app(OneCInvoiceSync::class)->apply($row, now()->addMinute());
        $this->assertNull($invoice->fresh()->onec_invoice_state['agreed']);
        $this->assertFalse($invoice->fresh()->onec_invoice_state['matches']);
        $this->assertSame('2632.20', $invoice->fresh()->total);
        $this->assertStringContainsString('расхождение с 1С', app(InvoiceAccounting::class)->exportStatus($invoice->fresh()));
        app(OneCInvoiceSync::class)->apply([...$row, 'Posted' => false], now()->subMinute());
        $this->assertTrue($invoice->fresh()->onec_invoice_state['posted']);
    }

    public function test_payment_deadline_accounts_for_transferred_working_saturdays(): void
    {
        $invoice = $this->invoice();
        $invoice->contracts()->create(['terms_snapshot' => ['payment_type' => 'prepayment', 'payment_days' => 1],
            'status' => 'generated', 'buyer_snapshot' => [], 'seller_snapshot' => []]);
        $resolver = app(\App\Services\CommercialContracts\InvoicePaymentDeadline::class);
        foreach (['2026-04-17' => '2026-04-22', '2026-04-24' => '2026-04-25', '2027-05-07' => '2027-05-08', '2027-05-08' => '2027-05-12'] as $date => $due) {
            $invoice->issued_at = $date;
            $this->assertSame($due, $resolver->resolve($invoice, null)->toDateString());
        }
    }

    public function test_contract_deadline_is_counted_from_invoice_and_exported_for_selected_buyer_contract(): void
    {
        $this->travelTo(now('Europe/Minsk')->setDate(2026, 12, 22)->setTime(12, 0));
        $user = User::factory()->create(['role' => 'admin', 'onec_user_key' => '00000000-0000-4000-8000-000000000099']);
        $invoice = $this->calculate($this->invoice(), $user);
        $invoice->update(['issued_at' => '2026-12-22', 'client_unp' => '123456789', 'client_company' => 'Компания']);
        $this->mappings($invoice, $user);
        $profile = $this->profile();
        $profile->update(['customer_mode' => 'company', 'payment_stage' => ['ВариантОплаты' => 'КредитСдвиг', 'Сдвиг' => 5]]);
        $buyer = '00000000-0000-4000-8000-000000000701';
        OneCReference::create(['kind' => 'counterparty', 'ref_key' => $buyer, 'owner_key' => '00000000-0000-4000-8000-000000000702', 'inn' => '123456789', 'description' => 'Компания']);
        $key = '00000000-0000-4000-8000-000000000703';
        $ref = OneCReference::create(['kind' => 'contract', 'ref_key' => $key, 'description' => 'Договор поставки № ДГ-2026-00007 от 22.12.2026',
            'data' => ['Контрагент_Key' => $buyer, 'Организация_Key' => $profile->header['Организация_Key']]]);
        $invoice->contracts()->create(['number' => 'ДГ-2026-00007', 'terms_snapshot' => ['payment_type' => 'prepayment', 'payment_days' => 3, 'delivery_method' => 'pickup'],
            'status' => 'generated', 'buyer_snapshot' => ['unp' => '123456789'], 'seller_snapshot' => []]);
        $export = app(OneCInvoiceExport::class);
        $body = $export->preview($invoice->fresh(), $profile->id, $user)['body'];
        $stage = $body['ЭтапыГрафикаОплаты'][0];
        $this->assertFalse($body['Posted']);
        $this->assertSame('ПредоплатаДоОтгрузки', $stage['ВариантОплаты']);
        $this->assertSame('2026-12-28T00:00:00', $stage['ДатаПлатежа']);
        $this->assertSame(6, $stage['Сдвиг']);
        $this->assertSame(100, $stage['ПроцентПлатежа']);
        $this->assertSame(2632.20, $stage['СуммаПлатежа']);
        $this->travel(1)->day();
        $this->assertSame(5, $export->preview($invoice->fresh(), $profile->id, $user, $key)['body']['ЭтапыГрафикаОплаты'][0]['Сдвиг']);
        $ref->update(['description' => 'Договор ДГ-2026-000070']);
        $this->assertStringNotContainsString('28.12.2026', $export->preview($invoice->fresh(), $profile->id, $user, $key)['body']['Комментарий']);
    }

    public function test_pickup_exports_payment_terms_and_overrides_only_explicit_full_prepayment(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'onec_user_key' => '00000000-0000-4000-8000-000000000099']);
        $invoice = $this->calculate($this->invoice(), $user);
        $this->mappings($invoice, $user);
        $profile = $this->profile();
        $profile->update([
            'payment_stage' => ['ВариантОплаты' => 'КредитСдвиг', 'ВариантОтсчета' => 'ОтДатыОтгрузки', 'Сдвиг' => 5],
            'meta' => [...$profile->meta, 'keys' => [...$profile->meta['keys'], 'ДополнительнаяИнформацияПоДоставке'],
                'payment_keys' => ['ПроцентПлатежа', 'СуммаПлатежа']],
        ]);
        foreach (['100% предоплата.', '100% предоплата по безналичному расчёту.', '50% предоплата, 50% перед отгрузкой.', ''] as $terms) {
            $invoice->update(['payment_terms' => $terms, 'delivery_terms' => 'На склад клиента']);
            $body = app(OneCInvoiceExport::class)->preview($invoice->fresh(), $profile->id, $user)['body'];
            $this->assertSame(trim("Самовывоз\n".$terms), $body['ДополнительнаяИнформацияПоДоставке']);
            $this->assertSame('', $body['АдресДоставки']);
            $this->assertFalse($body['Posted']);
            $stage = $body['ЭтапыГрафикаОплаты'][0];
            $full = str_starts_with($terms, '100%');
            $this->assertSame($full ? 'ПредоплатаДоОтгрузки' : 'КредитСдвиг', $stage['ВариантОплаты']);
            $this->assertSame($full ? 'ОтДатыЗаказа' : 'ОтДатыОтгрузки', $stage['ВариантОтсчета']);
            $this->assertSame($full ? 0 : 5, $stage['Сдвиг']);
            $this->assertSame(100, $stage['ПроцентПлатежа']);
            $this->assertSame(2632.20, $stage['СуммаПлатежа']);
            if ($terms !== '') {
                $this->assertStringContainsString($terms, $body['Комментарий']);
            }
        }
    }

    public function test_contract_pickup_takes_precedence_and_supply_comes_from_1c(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'onec_user_key' => '00000000-0000-4000-8000-000000000099']);
        $invoice = $this->calculate($this->invoice(), $user);
        $invoice->update(['delivery_to_client' => true, 'delivery_terms' => 'На склад клиента']);
        $invoice->contracts()->create(['terms_snapshot' => ['delivery_method' => 'pickup'], 'status' => 'generated', 'buyer_snapshot' => [], 'seller_snapshot' => []]);
        $this->mappings($invoice, $user);
        $profile = $this->profile();
        $profile->update(['header' => [...$profile->header, 'Статус' => 'НеСогласован']]);
        $body = app(OneCInvoiceExport::class)->preview($invoice->fresh(), $profile->id, $user)['body'];
        $this->assertSame('Самовывоз', $body['СпособДоставки']);
        $this->assertSame('', $body['АдресДоставки']);
        $this->assertSame('КОбеспечению', $body['Статус']);
        $invoice->forceFill(['onec_invoice_state' => ['posted' => true, 'matches' => true, 'deleted' => false, 'order_state' => ['Состояние' => 'ВПроцессеОтгрузки'], 'supply' => ['ready' => 4, 'total' => 4, 'waiting' => 0]]]);
        $this->assertStringContainsString('В процессе отгрузки', app(InvoiceAccounting::class)->reconciliationStatus($invoice));
        $this->assertSame('В процессе отгрузки · 4/4', app(InvoiceAccounting::class)->shipmentSummary($invoice));
        $invoice->onec_invoice_state = ['matches' => false];
        $this->assertSame('Расхождение с 1С', app(InvoiceAccounting::class)->shipmentSummary($invoice));
    }

    public function test_invoice_scheme_is_isolated_from_regular_orders_and_wrong_seller_is_rejected(): void
    {
        $profile = $this->profile();
        $this->assertNull(app(OneCOrderProfiles::class)->forOrder(false));
        $user = User::factory()->create(['role' => 'admin']);
        $invoice = $this->calculate($this->invoice(), $user);
        $profile->update(['meta' => [...$profile->meta, 'invoice_seller_unp' => '999999999']]);
        $this->expectExceptionMessage('УНП продавца');
        app(OneCInvoiceExport::class)->preview($invoice, $profile->id, $user);
    }

    public function test_company_buyer_is_resolved_by_tax_id_and_contract_is_explicit_when_ambiguous(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'onec_user_key' => '00000000-0000-4000-8000-000000000099']);
        $invoice = $this->calculate($this->invoice(), $user);
        $invoice->update(['client_unp' => '123456789', 'client_company' => 'Тестовая компания', 'delivery_to_client' => true]);
        $this->mappings($invoice, $user);
        $profile = $this->profile();
        $profile->update(['customer_mode' => 'company']);
        $buyer = '00000000-0000-4000-8000-000000000701';
        $partner = '00000000-0000-4000-8000-000000000702';
        OneCReference::create(['kind' => 'counterparty', 'ref_key' => $buyer, 'owner_key' => $partner, 'inn' => '123456789', 'description' => 'Компания']);
        foreach ([703, 704] as $n) {
            OneCReference::create(['kind' => 'contract', 'ref_key' => sprintf('00000000-0000-4000-8000-%012d', $n), 'description' => 'Договор '.$n,
                'data' => ['Контрагент_Key' => $buyer, 'Организация_Key' => $profile->header['Организация_Key']]]);
        }
        $export = app(OneCInvoiceExport::class);
        try {
            $export->preview($invoice->fresh(), $profile->id, $user);
            $this->fail('Two contracts must not silently pick the first.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString('несколько договоров', $exception->getMessage());
        }
        $contract = '00000000-0000-4000-8000-000000000704';
        try {
            $export->preview($invoice->fresh(), $profile->id, $user, $contract);
            $this->fail('Delivery must have an address');
        } catch (DomainException $e) {
            $this->assertStringContainsString('адрес доставки', $e->getMessage());
        }
        $preview = $export->preview($invoice->fresh(), $profile->id, $user, $contract, address: 'Минск, ул. Тестовая, 1');
        $this->assertSame('Минск, ул. Тестовая, 1', $preview['body']['АдресДоставки']);
        $this->assertSame($buyer, $preview['body']['Контрагент_Key']);
        $this->assertSame($partner, $preview['body']['Партнер_Key']);
        $this->assertSame($contract, $preview['body']['Договор_Key']);
        $this->assertSame('ДоКлиента', $preview['body']['СпособДоставки']);
        $this->expectExceptionMessage('не относится');
        $export->preview($invoice->fresh(), $profile->id, $user, '00000000-0000-4000-8000-000000000705');
    }

    public function test_invoice_and_linked_order_cannot_both_be_exported(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'onec_user_key' => '00000000-0000-4000-8000-000000000099']);
        $invoice = $this->calculate($this->invoice(), $user);
        $this->mappings($invoice, $user);
        $profile = $this->profile();
        $order = Order::create(['commercial_document_id' => $invoice->id, 'number' => 'TEST-DUP', 'status' => 'new',
            'customer_name' => 'Тест', 'customer_phone' => '+375290000000', 'subtotal' => 2632.20, 'total' => 2632.20]);
        $invoice->update(['source_order_id' => $order->id]);
        $order->update(['commercial_document_id' => null]);
        app(OneCInvoiceExport::class)->enqueue($invoice, $profile->id, $user);
        $problems = app(OneCOrderExport::class)->problems($order, $profile, []);
        $this->assertNotEmpty(array_filter($problems, fn ($problem) => str_contains($problem, 'Второй заказ не создаётся')));
    }

    public function test_sent_invoice_preserves_lines_and_reads_margin_and_payment_from_order_register(): void
    {
        $invoice = $this->invoice();
        $invoice->update(['status' => 'sent', 'client_unp' => '123', 'seller_snapshot' => ['unp' => '456']]);
        $actor = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($actor);
        Livewire::test(ViewCommercialDocument::class, ['record' => $invoice->id])
            ->assertActionVisible('invoice_attach')->mountAction('invoice_attach')->assertActionMounted('invoice_attach');
        $guid = (string) Str::uuid();
        $row = ['Ref_Key' => $guid, 'Number' => '2301', 'Posted' => true, 'DeletionMark' => false,
            'СуммаДокумента' => 2632.04, 'ЦенаВключаетНДС' => false, 'DataVersion' => 'v1',
            'Контрагент_Key' => 'a', 'Организация_Key' => 'b', 'Валюта_Key' => 'c', 'Статус' => 'Закрыт'];
        $refs = ['buyer' => [['Ref_Key' => 'a', 'DeletionMark' => false, 'ИНН' => '123']],
            'seller' => [['Ref_Key' => 'b', 'DeletionMark' => false, 'ИНН' => '456']],
            'currency' => [['Ref_Key' => 'c', 'DeletionMark' => false, 'Description' => 'BYN']]];
        $ids = [];
        foreach ($invoice->items->reverse() as $item) {
            $id = (string) Str::uuid();
            $ids[] = $item->id;
            OneCItem::create(['ref_key' => $id, 'description' => $item->name, 'code' => 'TS'.$item->id, 'cost_net' => 1, 'deletion_mark' => false, 'synced_at' => now()]);
            $row['Товары'][] = ['Номенклатура_Key' => $id, 'Количество' => $item->quantity, 'Цена' => $item->unit_price,
                'Сумма' => $item->line_total, 'СуммаНДС' => 0, 'СуммаСНДС' => $item->line_total];
        }
        $plan = app(InvoiceLookup::class)->prepare($invoice, $row, $refs);
        $invoice->forceFill(['onec_invoice_guid' => $guid, 'onec_invoice_state' => ['expected' => $plan['expected'], 'item_ids' => $ids]])->saveQuietly();
        $sync = app(OneCInvoiceSync::class);
        $sync->apply($row, now(), [['Заказ' => $guid, 'Состояние' => 'Закрыт', 'ПроцентОплаты' => 0, 'СуммаДолга' => 0]]);
        $this->assertStringContainsString('Закрыт · оплата не подтверждена', app(InvoiceAccounting::class)->exportStatus($invoice->refresh()));
        $report = app(InvoiceMargin::class)->report($invoice);
        $this->assertTrue($report['complete']);
        $this->assertSame(2100, $report['cost']);
        $this->assertSame('Ниппель', $report['rows'][$ids[3]]['card']->description);
        $sync->apply($row, now()->addMinute(), [['Заказ' => $guid, 'ПроцентОплаты' => 100]]);
        $this->assertStringContainsString('оплачен', app(InvoiceAccounting::class)->exportStatus($invoice->refresh()));
        $this->assertSame('sent', $invoice->status);
        Livewire::test(ViewCommercialDocument::class, ['record' => $invoice->id])
            ->assertActionHidden('invoice_attach')->assertActionHidden('invoice_export')->assertSee('Расчётная маржа')
            ->assertSee('Маржа от продажи')->assertSee('2 611,04 BYN');
    }

    public function test_manual_payment_is_distinct_from_the_1c_payment_in_list_and_card(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $invoice = $this->invoice();
        $state = ['posted' => true, 'deleted' => false, 'matches' => true,
            'order_state' => ['Состояние' => 'Закрыт', 'СуммаДолга' => 0, 'ПроцентОплаты' => 0]];
        $invoice->forceFill(['status' => 'paid', 'onec_invoice_number' => '00УТ-002301',
            'onec_invoice_guid' => (string) Str::uuid(), 'onec_invoice_state' => $state])->saveQuietly();

        foreach ([Livewire::test(ViewCommercialDocument::class, ['record' => $invoice->id]),
            Livewire::test(ListCommercialDocuments::class)->set('activeTab', 'invoices')] as $screen) {
            $screen->assertSee('Оплачен вручную')->assertSee('Оплата по данным 1С: 0%')
                ->assertDontSee('оплата не подтверждена');
        }
        foreach ([25 => 'оплачено 25% по данным 1С', 100 => 'оплачен по данным 1С'] as $percent => $label) {
            $state['order_state']['ПроцентОплаты'] = $percent;
            $invoice->onec_invoice_state = $state;
            $this->assertStringContainsString($label, app(InvoiceAccounting::class)->exportStatus($invoice));
        }
        unset($state['order_state']['ПроцентОплаты']);
        $invoice->onec_invoice_state = $state;
        $this->assertStringContainsString('Нет данных об оплате из 1С', app(InvoiceAccounting::class)->exportStatus($invoice));
        $this->assertDatabaseCount('onec_agent_tasks', 0);
    }

    private function pdfHtml(CommercialDocument $invoice): string
    {
        return view('pdf.commercial-document', ['document' => $invoice, 'seller' => config('legal.commercial_documents'),
            'logo' => null, 'amountWords' => 'тестовый расчёт', 'productCards' => [], 'portalUrl' => null, 'portalQr' => null])->render();
    }

    public function test_existing_posted_order_links_once_with_exact_lines_and_no_export(): void
    {
        $invoice = $this->invoice();
        $invoice->update(['client_unp' => '123456789', 'seller_snapshot' => ['unp' => '987654321']]);
        $actor = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $source = IntegrationSource::updateOrCreate(['code' => 'onec'], ['name' => '1C']);
        $ref = fn ($key) => ['Ref_Key' => $key, 'DeletionMark' => false];
        $order = $ref('00000000-0000-4000-8000-000000002503') + [
            'Number' => '00УТ-002503', 'Date' => today()->toDateString(), 'Posted' => true, 'DataVersion' => 'v1',
            'СуммаДокумента' => 2632.20, 'ЦенаВключаетНДС' => false,
            'Контрагент_Key' => 'buyer', 'Организация_Key' => 'seller', 'Валюта_Key' => 'currency',
        ];
        $data = [
            'buyer' => [$ref('buyer') + ['ИНН' => '123456789']], 'seller' => [$ref('seller') + ['ИНН' => '987654321 ']],
            'currency' => [$ref('currency') + ['Description' => 'BYN']], 'vat' => [$ref('vat') + ['Description' => '20%']],
        ];
        foreach ([
            [1, 'Кран', 4, 165.11, 660.44, 132.09, 792.53],
            [2, 'WESTER WRV 300', 1, 987.5, 987.5, 197.5, 1185],
            [0, 'Ниппель', 10, 11.33, 113.30, 22.66, 135.96],
            [3, 'Труба', 0.176, 2456, 432.26, 86.45, 518.71],
        ] as [$i, $name, $qty, $price, $net, $vat, $gross]) {
            $key = (string) Str::uuid();
            $data['item_ids'][] = $invoice->items[$i]->id;
            $data['goods'][] = $ref($key) + ['Description' => $name, 'ЕдиницаИзмерения_Key' => 'unit',
                'ЕдиницаИзмерения' => $ref('unit') + ['Description' => $i === 3 ? 'т' : 'шт']];
            IntegrationProduct::create(['integration_source_id' => $source->id, 'external_id' => $key, 'name' => $name]);
            $order['Товары'][] = ['Номенклатура_Key' => $key, 'Количество' => $qty, 'Цена' => $price, 'Сумма' => $net,
                'СуммаНДС' => $vat, 'СуммаСНДС' => $gross, 'СтавкаНДС_Key' => 'vat', 'Отменено' => false,
                'Упаковка_Key' => '00000000-0000-0000-0000-000000000000', 'Характеристика_Key' => '00000000-0000-0000-0000-000000000000'];
        }
        $data['orders'] = [$order];
        $service = app(ExistingInvoice::class);
        $number = $order['Number'];
        $token = $service->prepare($invoice, $number, $data)['token'];
        foreach (['buyer', 'amount', 'duplicate', 'mapping'] as $case) {
            $invalid = $data;
            match ($case) {
                'buyer' => $invalid['buyer'][0]['ИНН'] = '000000000',
                'amount' => $invalid['orders'][0]['Товары'][0]['СуммаНДС'] = 132.08,
                'duplicate' => $invalid['orders'][] = $order,
                'mapping' => $invalid['item_ids'][1] = $invalid['item_ids'][0],
            };
            try {
                $service->prepare($invoice, $number, $invalid);
                $this->fail($case);
            } catch (DomainException) {
                $this->assertNull($invoice->refresh()->onec_invoice_guid);
            }
        }
        $invoice->refresh();
        $this->assertSame($token, $service->prepare($invoice, $number, $data)['token']);
        $changed = $data;
        $changed['orders'][0]['DataVersion'] = 'v2';
        try {
            $service->link($invoice, $number, $changed, $token, $actor);
            $this->fail('Stale preview accepted');
        } catch (DomainException $e) {
            $this->assertStringContainsString('изменились', $e->getMessage());
        }
        $this->assertSame('2632.04', $invoice->refresh()->total);
        $linked = $service->link($invoice, $number, $data, $token, $actor);
        $this->assertTrue($linked->onec_invoice_state['matches']);
        $this->assertSame('2632.20', $linked->total);
        $this->assertSame('438.70', $linked->vat_total);
        $this->assertSame('WESTER WRV 300', $linked->items->find($data['item_ids'][1])->name);
        $this->assertSame('0.176', $linked->items->find($data['item_ids'][3])->accounting_quantity);
        $this->assertStringContainsString('2 456,00', $this->pdfHtml($linked));
        $this->assertStringContainsString('WESTER', $this->pdfHtml($linked));
        $other = $this->invoice();
        Livewire::actingAs($actor)->test(ListCommercialDocuments::class)
            ->set('activeTab', 'invoices')
            ->assertSee('Заказ 1С')->assertSee('Не связан')->assertSee('00УТ-002503')
            ->assertSee('проведён · суммы совпадают')
            ->searchTable('2503')->assertCanSeeTableRecords([$linked])->assertCanNotSeeTableRecords([$other]);
        $order['Товары'][3]['Цена'] = 2456.02;
        app(OneCInvoiceSync::class)->apply($order, now()->addMinute());
        $this->assertFalse($linked->refresh()->onec_invoice_state['matches']);
        $this->assertSame('2632.20', $linked->total);
        $this->assertDatabaseCount('onec_agent_tasks', 0);
        $this->expectException(DomainException::class);
        $service->link($invoice, $number, $data, $token, $actor);
    }
}
