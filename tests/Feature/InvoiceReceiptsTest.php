<?php

namespace Tests\Feature;

use App\Filament\Resources\CommercialDocuments\Pages\ViewCommercialDocument;
use App\Models\CommercialDocument;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\OneCItem;
use App\Models\OneCOrderProfile;
use App\Models\OneCReference;
use App\Models\User;
use App\Services\CommercialDocuments\InvoiceReceipts;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use App\Services\Integrations\OneCBridge\OneCPurchaseCosts;
use App\Services\Integrations\OneCBridge\QuickPurchase;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class InvoiceReceiptsTest extends TestCase
{
    use RefreshDatabase;

    private function setupData(): array
    {
        $user = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($user);
        $org = (string) Str::uuid();
        $item = (string) Str::uuid();
        $unit = (string) Str::uuid();
        $cp = (string) Str::uuid();
        $partner = (string) Str::uuid();
        $contract = (string) Str::uuid();
        $vat = (string) Str::uuid();
        $doc = CommercialDocument::create(['type' => 'invoice', 'status' => 'draft', 'currency' => 'BYN', 'client_name' => 'Тест', 'issued_at' => '2026-12-16']);
        $line = $doc->items()->create(['name' => 'Фитинг', 'sku' => 'BEREG-1234567', 'unit' => 'шт', 'quantity' => 4, 'unit_price' => 12, 'vat_rate' => 20, 'discount_percent' => 0]);
        foreach ([['unit', $unit, 'шт'], ['counterparty', $cp, 'Завод'], ['contract', $contract, 'Договор'], ['vat_rate', $vat, '20%']] as [$kind,$ref,$desc]) {
            OneCReference::create(['kind' => $kind, 'ref_key' => $ref, 'description' => $desc, 'inn' => '123456789', 'owner_key' => $partner, 'data' => ['Организация_Key' => $org, 'Контрагент_Key' => $cp]]);
        }
        OneCItem::create(['ref_key' => $item, 'unit_key' => $unit, 'description' => 'Фитинг (1234567)', 'article' => '1234567']);
        $source = IntegrationSource::updateOrCreate(['code' => 'onec'], ['name' => '1C']);
        $card = IntegrationProduct::create(['integration_source_id' => $source->id, 'external_id' => $item, 'name' => 'Фитинг (1234567)']);
        foreach (['660', '1660'] as $n) {
            DB::table('onec_purchase_lines')->insert(['doc_key' => (string) Str::uuid(), 'doc_date' => '2026-12-16', 'doc_number' => '00УТ-00'.$n, 'line_number' => 1, 'quantity' => 5, 'item_key' => $item, 'organization_key' => $org, 'currency_key' => OneCPurchaseCosts::BYN, 'partner_key' => $partner, 'price_net' => 10, 'price_gross' => 12]);
        }
        foreach (['invoice', 'supplier'] as $type) {
            $p = OneCOrderProfile::create(['name' => $type, 'document' => $type, 'customer_mode' => 'retail', 'is_active' => true, 'header' => ['Организация_Key' => $org, 'Склад_Key' => (string) Str::uuid(), 'Валюта_Key' => OneCPurchaseCosts::BYN], 'row_defaults' => ['СтавкаНДС_Key' => $vat], 'meta' => ['invoice_seller_unp' => $doc->seller_snapshot['unp']]]);
        }
        $data = ['profile' => $p->id, 'contract' => $contract, 'unp' => '123456789', 'date' => '2026-12-16', 'number' => 'АБ123', 'currency' => 'BYN', 'gross' => '60', 'vat' => '10', 'rows' => [['quantity' => 5, 'unit' => 'шт', 'sku' => '1234567', 'net' => 50, 'vat' => 10, 'rate' => 20, 'gross' => 60, 'key' => $item]]];

        return [$user, $doc, $line, $card, $data];
    }

    public function test_match_and_confirm_invoice_only(): void
    {
        [, $d,$line,$card] = $this->setupData();
        $s = app(InvoiceReceipts::class);
        $r = $s->report($d, '660, 660', 2026);
        $this->assertSame([$line->id => $card->id], $r['suggestions']);
        $this->assertNull($line->fresh()->onec_integration_product_id);
        $s->confirm($d, ['numbers' => '660', 'year' => 2026, 'stamp' => $r['stamp'], 'choices' => $r['suggestions']]);
        $this->assertSame($card->id, $line->fresh()->onec_integration_product_id);
        $this->assertSame(1000, array_values($s->report($d->fresh(), '660', 2026)['rows'])[0]['balance']);
        $this->assertDatabaseCount('onec_agent_tasks', 0);
        $this->expectException(DomainException::class);
        $s->confirm($d, ['numbers' => '660', 'year' => 2026, 'stamp' => $r['stamp'], 'choices' => $r['suggestions']]);
    }

    public function test_scanned_draft_requires_v26_and_cannot_repeat(): void
    {
        [$u,,,,$data] = $this->setupData();
        $s = app(QuickPurchase::class);
        $this->assertSame($data['rows'][0]['key'], $s->recognize($data)['rows'][0]['key']);
        $task = $s->queue($data, true, $u);
        $this->assertFalse($task->payload['body']['Posted']);
        $this->assertEquals(60, $task->payload['body']['СуммаДокумента']);
        $this->assertNull(app(OneCAgentTasks::class)->claimNext(null, 25));
        $this->assertSame($task->id, app(OneCAgentTasks::class)->claimNext(null, 26)->id);
        $this->expectException(DomainException::class);
        $s->queue($data, true, $u);
    }

    public function test_invalid_total_blocks_ocr(): void
    {
        [$u,,,,$data] = $this->setupData();
        $data['gross'] = '60.01';
        $this->expectException(DomainException::class);
        app(QuickPurchase::class)->queue($data, true, $u);
    }

    public function test_repeat_keeps_origin_and_creates_no_customer_order(): void
    {
        [$u,,,,$data] = $this->setupData();
        $s = app(QuickPurchase::class);
        $rows = $s->repeat($data['profile'], '660', 2026);
        $task = $s->queue([...$data, ...$rows, 'origin' => '660', 'year' => 2026], false, $u);
        $this->assertSame('onec_supplier_order', $task->type);
        $this->assertEquals(60, $task->payload['body']['СуммаДокумента']);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_photo_ocr_populates_form_without_enqueuing(): void
    {
        [,$doc,,,$data] = $this->setupData();
        config(['services.ai.api_key' => 'fixture', 'services.ai.api_url' => 'https://fixture.invalid']);
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode($data)]]]])]);
        $file = UploadedFile::fake()->createWithContent('bill.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
        Livewire::test(ViewCommercialDocument::class, ['record' => $doc->id])->mountAction('scan_purchase')
            ->set('mountedActions.0.data.scan', [$file])
            ->assertSet('mountedActions.0.data.number', 'АБ123')
            ->assertSet('mountedActions.0.data.rows.0.key', $data['rows'][0]['key']);
        $this->assertDatabaseCount('onec_agent_tasks', 0);
    }

    public function test_ambiguous_match_and_tampered_choice_cannot_write(): void
    {
        [,$doc,$line,$card] = $this->setupData();
        $new = (string) Str::uuid();
        $other = $card->replicate();
        $other->external_id = $new;
        $other->save();
        $m = OneCItem::firstWhere('ref_key', $card->external_id)->replicate();
        $m->ref_key = $new;
        $m->save();
        DB::table('onec_purchase_lines')->where('doc_number', '00УТ-001660')->update(['item_key' => $new]);
        $service = app(InvoiceReceipts::class);
        $r = $service->report($doc, '660 1660', 2026);
        $this->assertSame([], $r['suggestions']);
        $this->assertCount(2, $r['options'][$line->id]);
        $this->expectException(DomainException::class);
        $service->confirm($doc, ['year' => 2026, 'numbers' => '660 1660', 'stamp' => $r['stamp'], 'choices' => [$line->id => 999999]]);
    }

    public function test_invoice_actions_open(): void
    {
        [,$d] = $this->setupData();
        foreach (['scan_purchase', 'repeat_purchase', 'review_receipts'] as $action) {
            Livewire::test(ViewCommercialDocument::class, ['record' => $d->id])->mountAction($action)->assertActionMounted($action);
        }
    }
}
