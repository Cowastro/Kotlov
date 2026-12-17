<?php

namespace Tests\Feature;

use App\Models\CrmCounterparty;
use App\Models\User;
use App\Services\CommercialContracts\InvoiceSpecifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceSpecificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_specifications_are_scoped_numbered_and_reproducible(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]));
        $client = CrmCounterparty::create(['name' => 'Компания', 'unp' => '123456789']);
        $contract = $client->frameworkContracts()->create([
            'number' => 'ДГ-6', 'contract_date' => '2026-12-15', 'status' => 'generated',
            'seller_snapshot' => ['name' => 'Поставщик'], 'buyer_snapshot' => ['name' => 'Компания', 'unp' => $client->unp],
            'terms_snapshot' => ['payment_type' => 'prepayment', 'prepayment_percent' => 100, 'delivery_method' => 'pickup'],
        ]);
        $service = app(InvoiceSpecifications::class);
        foreach ([1, 2] as $number) {
            $invoice = $client->commercialDocuments()->create([
                'type' => 'invoice', 'client_unp' => $client->unp, 'issued_at' => '2026-12-16',
                'currency' => 'BYN', 'status' => 'paid', 'total' => '12.00',
            ]);
            $invoice->items()->create(['name' => 'Труба & кран', 'quantity' => 1, 'unit' => 'шт',
                'unit_price' => 12, 'vat_rate' => 20, 'line_total' => 12]);
            $invoice->recalculate();
            $spec = $service->create($invoice, $contract->id);
            $this->assertSame($number, $spec->number);
            $this->assertSame('2,00', $spec->snapshot['vat']);
            $this->assertSame($spec->id, $service->create($invoice, $contract->id)->id);
        }
        $xml = function () use ($service, $spec) {
            $tmp = tmpfile();
            fwrite($tmp, $service->render($spec, 'docx'));
            $zip = new \ZipArchive;
            $zip->open(stream_get_meta_data($tmp)['uri']);
            $text = $zip->getFromName('word/document.xml');
            $zip->close();
            fclose($tmp);

            return $text;
        };
        $this->assertStringContainsString('100% предоплата. Самовывоз.', $xml());
        $this->assertStringNotContainsString('округлены до копеек', $xml());
        $original = $spec->snapshot;
        $spec->snapshot = array_diff_key($original, ['terms' => true]);
        $this->assertStringContainsString('100% предоплата. Самовывоз.', $xml());
        $contract->update(['terms_snapshot' => ['delivery_method' => 'delivery']]);
        $this->assertStringNotContainsString('Самовывоз.', $xml());
        $this->assertStringNotContainsString('100% предоплата.', $xml());
        $spec->snapshot = $original;
        $this->assertStringContainsString('100% предоплата. Самовывоз.', $xml());
        $this->get(route('admin.invoice-specifications.file', [$spec, 'pdf']))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('PK', $this->get(route('admin.invoice-specifications.file', [$spec, 'docx']))->assertOk()->getContent());
        \Livewire\Livewire::test(\App\Filament\Resources\CommercialDocuments\Pages\ViewCommercialDocument::class, ['record' => $invoice->id])
            ->assertSee('Спецификация №2')->mountAction('specification')->assertActionDataSet(['contract_id' => $contract->id]);
        $invoice->update(['crm_counterparty_id' => null]);
        $this->expectException(\DomainException::class);
        $service->create($invoice, $contract->id);
    }
}
