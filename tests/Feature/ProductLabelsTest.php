<?php

namespace Tests\Feature;

use App\Filament\Pages\ProductLabels;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Category;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\OneCAgentTask;
use App\Models\OneCReference;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductLabelBatch;
use App\Models\ProductLabelDocument;
use App\Models\User;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\ProductLabels\LabelBarcode;
use App\Services\ProductLabels\LabelDocument;
use App\Services\ProductLabels\LabelMarking;
use App\Services\ProductLabels\LabelOneCRead;
use App\Services\ProductLabels\LabelOneCSchema;
use App\Services\ProductLabels\LabelPdf;
use App\Services\ProductLabels\LabelPreview;
use App\Services\ProductLabels\LabelSync;
use Carbon\Carbon;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\LabelOneCFixture;
use Tests\TestCase;

class ProductLabelsTest extends TestCase
{
    use LabelOneCFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-16 12:00:00 UTC');
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fixture(): array
    {
        $d = json_decode(file_get_contents(base_path('tests/Fixtures/product-labels/order.json')), true);
        $d['exported_at'] = now()->subMinute()->toIso8601String();

        return $d;
    }

    private function doc(?array $data = null): ProductLabelDocument
    {
        $data ??= $this->fixture();

        return app(LabelDocument::class)->save($data, $this->nativeSource($data));
    }

    private function input(array $p): array
    {
        return ['fingerprint' => $p['fingerprint'], 'selected' => ['1', '2'], 'format' => $p['format'], 'dpi' => $p['dpi'], 'nonce' => (string) Str::uuid(), 'reviewed' => 1];
    }

    public function test_number_lookup_has_explicit_document_choice_and_queues_only_read_tasks(): void
    {
        OneCReference::create(['kind' => 'order', 'ref_key' => (string) Str::uuid(), 'description' => '00УТ-002186', 'code' => '2026-11-04T14:15:07', 'deletion_mark' => false, 'synced_at' => now(), 'data' => []]);
        $this->get(ProductLabels::getUrl())->assertOk()->assertSee('Например, 2186')->assertSee('Из реализации')->assertSee('Из заказа')->assertDontSee('00УТ-002186');
        $this->post(route('product-labels.lookup'), ['number' => '2186', 'document_type' => 'shipment'])->assertRedirect();
        $task = OneCAgentTask::where('payload->label_entity', 'Document_РеализацияТоваровУслуг')->firstOrFail();
        $this->assertSame('odata_read', $task->type);
        $this->assertStringContainsString('Document_', urldecode($task->payload['queries']['label_orders']));
        $this->assertStringContainsString("endswith(Number,'2186')", urldecode($task->payload['queries']['label_orders']));
        $this->get(ProductLabels::getUrl(['task' => $task->id]))->assertOk()->assertSee('value="shipment" selected', false)->assertSee('value="2186"', false);
        $this->assertSame(2, OneCAgentTask::count());
        $this->assertDatabaseCount('orders', 0);
        $this->assertTrue(LabelOneCRead::lookupMatches('2186', '00УТ-002186'));
        $this->assertFalse(LabelOneCRead::lookupMatches('2186', '00УТ-012186'));
        $this->post(route('product-labels.lookup'), ['number' => '2186', 'document_type' => 'order'])->assertRedirect();
        $this->assertTrue(OneCAgentTask::where('payload->label_entity', 'Document_ЗаказКлиента')->exists());
    }

    public function test_shipment_details_preserve_selected_entity_and_exact_document_id(): void
    {
        $data = $this->fixture();
        $source = $this->nativeSource($data);
        $payload = $source->payload;
        $payload['label_entity'] = LabelOneCRead::ENTITIES['shipment'];
        $source->update(['payload' => $payload]);
        $meta = app(LabelOneCRead::class)->metadata();
        Storage::disk('local')->put(ODataReadTaskHandler::file($meta, 'label_metadata'), file_get_contents(base_path('tests/Fixtures/product-labels/metadata.xml')));
        $meta->update(['status' => OneCAgentTask::DONE, 'payload' => array_merge($meta->payload, ['parts' => ['label_metadata' => ['code' => 200]]])]);
        $details = app(LabelOneCRead::class)->details($source, $meta, $data['document_key']);
        $this->assertSame('odata_read', $details->type);
        $this->assertSame(LabelOneCRead::ENTITIES['shipment'], $details->payload['label_entity']);
        $query = urldecode($details->payload['queries']['label_orders']);
        $this->assertStringContainsString('Document_РеализацияТоваровУслуг', $query);
        $this->assertStringContainsString($data['document_key'], $query);
        $this->assertStringNotContainsString('Document_ЗаказКлиента', $query);
        $this->assertDatabaseCount('orders', 0);
    }

    private function unpackagedSource(): OneCAgentTask
    {
        $source = $this->nativeSource($this->fixture());
        $zero = '00000000-0000-0000-0000-000000000000';
        foreach (['label_orders', 'label_items', 'label_barcodes'] as $part) {
            $json = ODataReadTaskHandler::part($source, $part)['json'];
            foreach ($json['value'] as &$row) {
                if ($part === 'label_orders') {
                    foreach ($row['Товары'] as &$line) {
                        $line['Упаковка_Key'] = $zero;
                        $line['КоличествоУпаковок'] = $line['Количество'];
                    }
                    unset($line);
                } elseif ($part === 'label_items') {
                    $row['ИспользоватьУпаковки'] = false;
                    $row['ЕдиницаИзмерения_Key'] = 'eeeeeeee-0000-0000-0000-000000000001';
                    $row['ЕдиницаИзмерения'] = ['Ref_Key' => $row['ЕдиницаИзмерения_Key'], 'Description' => 'шт', 'DeletionMark' => false, 'Числитель' => 0, 'Знаменатель' => 0];
                    $row['ДополнительныеРеквизиты'] = [];
                } else {
                    $row['Упаковка_Key'] = $zero;
                    unset($row['ТипШтрихкода']);
                }
            }
            unset($row);
            Storage::disk('local')->put(ODataReadTaskHandler::file($source, $part), json_encode($json));
        }
        $p = $source->payload;
        $p['label_barcode_schema'] = ['unit_field' => 'Упаковка_Key', 'type_field' => null];
        $source->update(['payload' => $p]);

        return $source;
    }

    public function test_empty_package_uses_verified_base_unit_and_does_not_invent_encoding_or_marking(): void
    {
        $source = $this->unpackagedSource();
        $data = app(LabelOneCRead::class)->fromTask($source);
        $this->assertSame('00000000-0000-0000-0000-000000000000', $data['lines'][0]['package_key']);
        $this->assertSame('4680205441370', $data['lines'][0]['barcode']['code']);
        $this->assertNull($data['lines'][0]['barcode']['type']);
        $this->assertFalse($data['lines'][0]['marking']['confirmed']);
        $doc = app(LabelDocument::class)->save($data, $source);
        foreach (['40x42', '70x100'] as $format) {
            $preview = app(LabelPreview::class)->inspect($doc, null, $format, 300);
            $this->assertNotEmpty($preview['rows'][0]['errors']);
            $this->assertNotEmpty($preview['rows'][0]['preview_text']);
            $this->get(ProductLabels::getUrl(['document' => $doc->id, 'format' => $format]))->assertOk()->assertSee('Неполный предпросмотр');
        }
        $this->expectException(DomainException::class);
        app(LabelPreview::class)->issue($doc, null, $this->input($preview));
    }

    public function test_piece_with_packages_uses_only_the_exact_base_barcode(): void
    {
        $source = $this->unpackagedSource();
        $items = ODataReadTaskHandler::part($source, 'label_items')['json'];
        $items['value'][0]['ИспользоватьУпаковки'] = true;
        $items['value'][0]['ИспользованиеХарактеристик'] = 'НеИспользовать';
        $items['value'][0]['ЕдиницаИзмерения']['ТипИзмеряемойВеличины'] = 'КоличествоШтук';
        Storage::disk('local')->put(ODataReadTaskHandler::file($source, 'label_items'), json_encode($items));

        $bars = ODataReadTaskHandler::part($source, 'label_barcodes')['json'];
        $orders = ODataReadTaskHandler::part($source, 'label_orders')['json'];
        $orders['value'][0]['Товары'][0]['Характеристика_Key'] = $bars['value'][0]['Характеристика_Key'] = '00000000-0000-0000-0000-000000000000';
        Storage::disk('local')->put(ODataReadTaskHandler::file($source, 'label_orders'), json_encode($orders));
        $pack = $bars['value'][0];
        $pack['Упаковка_Key'] = (string) Str::uuid();
        $pack['Штрихкод'] = '4680205431180';
        array_unshift($bars['value'], $pack);
        $file = ODataReadTaskHandler::file($source, 'label_barcodes');
        Storage::disk('local')->put($file, json_encode($bars));
        $data = app(LabelOneCRead::class)->fromTask($source);
        $this->assertSame('4680205441370', $data['lines'][0]['barcode']['code']);

        array_splice($bars['value'], 1, 1);
        Storage::disk('local')->put($file, json_encode($bars));
        $this->expectException(DomainException::class);
        app(LabelOneCRead::class)->fromTask($source);
    }

    public function test_empty_package_requires_verified_piece_and_one_to_one_quantity(): void
    {
        $source = $this->unpackagedSource();
        $original = ODataReadTaskHandler::part($source, 'label_items')['json'];
        foreach (['enabled', 'unit_missing', 'wrong_id', 'kg', 'deleted'] as $case) {
            $json = $original;
            $item = &$json['value'][0];
            if ($case === 'enabled') {
                $item['ИспользоватьУпаковки'] = true;
            }
            if ($case === 'unit_missing') {
                unset($item['ЕдиницаИзмерения']);
            }
            if ($case === 'wrong_id') {
                $item['ЕдиницаИзмерения']['Ref_Key'] = (string) Str::uuid();
            }
            if ($case === 'kg') {
                $item['ЕдиницаИзмерения']['Description'] = 'кг';
            }
            if ($case === 'deleted') {
                $item['ЕдиницаИзмерения']['DeletionMark'] = true;
            }
            unset($item);
            Storage::disk('local')->put(ODataReadTaskHandler::file($source, 'label_items'), json_encode($json));
            try {
                app(LabelOneCRead::class)->fromTask($source);
                $this->fail('Invalid base unit was accepted: '.$case);
            } catch (DomainException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        Storage::disk('local')->put(ODataReadTaskHandler::file($source, 'label_items'), json_encode($original));
        $json = ODataReadTaskHandler::part($source, 'label_orders')['json'];
        $json['value'][0]['Товары'][0]['КоличествоУпаковок'] = 999;
        Storage::disk('local')->put(ODataReadTaskHandler::file($source, 'label_orders'), json_encode($json));
        $this->expectException(DomainException::class);
        app(LabelOneCRead::class)->fromTask($source);
    }

    public function test_explicit_onec_template_supplies_encoding_after_fresh_read_and_rejects_conflict(): void
    {
        $source = $this->unpackagedSource();
        $key = (string) Str::uuid();
        $p = $source->payload;
        $p['queries']['label_templates'] = 'fixture';
        $p['parts']['label_templates'] = ['code' => 200];
        $source->update(['payload' => $p]);
        $template = ['Ref_Key' => $key, 'Description' => 'Synthetic 1C label', 'DeletionMark' => false, 'ТипШтрихкода' => 'EAN13', 'Назначение' => 'ЭтикеткаДляТоваров', 'ДляЧего_Type' => 'StandardODATA.Catalog_Номенклатура', 'ДляЧего' => '00000000-0000-0000-0000-000000000000'];
        Storage::disk('local')->put(ODataReadTaskHandler::file($source, 'label_templates'), json_encode(['value' => [$template]]));
        $wrong = $template;
        $wrong['Ref_Key'] = (string) Str::uuid();
        $wrong['Назначение'] = 'ЭтикеткаДляДоставки';
        Storage::disk('local')->put(ODataReadTaskHandler::file($source, 'label_templates'), json_encode(['value' => [$template, $wrong]]));
        $this->assertCount(1, app(LabelOneCRead::class)->templates($source));
        $this->assertNull(app(LabelOneCRead::class)->fromTask($source)['lines'][0]['barcode']['type']);
        $read = app(LabelOneCRead::class)->withTemplate($source, $key);
        $this->assertSame('odata_read', $read->type);
        $this->assertSame($key, $read->payload['label_template_key']);
        $this->assertStringContainsString($key, urldecode($read->payload['queries']['label_templates']));
        $p['label_template_key'] = $key;
        $source->update(['payload' => $p]); // completed isolated reply of selected-template GET
        $data = app(LabelOneCRead::class)->fromTask($source);
        $this->assertSame('EAN13', $data['lines'][0]['barcode']['type']);
        $this->assertStringContainsString($key, $data['lines'][0]['barcode']['evidence']);
        $this->assertFalse($data['lines'][0]['marking']['confirmed']);
        $doc = app(LabelDocument::class)->save($data, $source);
        $refresh = app(LabelSync::class)->refresh($doc);
        $this->assertSame($key, $refresh->payload['label_template_key']);
        $p['label_barcode_schema']['type_field'] = 'ТипШтрихкода';
        $source->update(['payload' => $p]);
        $codes = ODataReadTaskHandler::part($source, 'label_barcodes')['json'];
        $codes['value'][0]['ТипШтрихкода'] = 'EAN8';
        Storage::disk('local')->put(ODataReadTaskHandler::file($source, 'label_barcodes'), json_encode($codes));
        try {
            app(LabelOneCRead::class)->fromTask($source);
            $this->fail('A conflicting native type must block the selected template.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('противоречит', $e->getMessage());
        }
        $template['DeletionMark'] = true;
        Storage::disk('local')->put(ODataReadTaskHandler::file($source, 'label_templates'), json_encode(['value' => [$template]]));
        $this->expectException(DomainException::class);
        app(LabelOneCRead::class)->fromTask($source);
    }

    public function test_cancelled_reference_does_not_offer_an_empty_label_document(): void
    {
        $ref = new OneCReference(['ref_key' => (string) Str::uuid(), 'description' => '00УТ-002186', 'data' => ['transfer' => ['lines' => [['cancelled' => true]]]]]);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('нет действующих строк');
        app(LabelOneCRead::class)->fromReference($ref);
    }

    public function test_standalone_preview_pdf_counts_and_idempotency(): void
    {
        $d = $this->doc();
        $this->assertSame($d->id, $this->doc()->id);
        $p = app(LabelPreview::class)->inspect($d, null, '70x100', 203);
        $this->assertEmpty($p['errors']);
        foreach ($p['rows'] as $r) {
            $this->assertEmpty($r['errors']);
        }
        $in = $this->input($p);
        $b = app(LabelPreview::class)->issue($d, null, $in);
        $this->assertSame($b->id, app(LabelPreview::class)->issue($d, null, $in)->id);
        $in['dpi'] = (string) $in['dpi'];
        $this->assertSame($b->id, app(LabelPreview::class)->issue($d, null, $in)->id);
        $this->get(route('product-labels.pdf', $b))->assertStatus(409);
        $this->completeBatch($b);
        $pdf = $this->get(route('product-labels.pdf', $b))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('product_label_documents', 1);
        $this->assertDatabaseCount('product_label_batches', 1);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
        $this->get(ProductLabels::getUrl(['document' => $d->id]))->assertOk()->assertSee('40 × 42')->assertSee('70 × 100')->assertSee('TS.FRT.TRB.0150.83374');
        $this->get(ProductLabels::getUrl(['document' => $d->id, 'format' => '70x100', 'dpi' => 203]))->assertOk()->assertSee('СанБизнесГруп');
    }

    public function test_ean_width_and_checksum_not_blindly_scaled(): void
    {
        $b = app(LabelBarcode::class);
        $l = $b->layout('4680205441370', 'EAN13', 300, '40x42');
        $this->assertSame(4, $l['dots']);
        $this->assertEqualsWithDelta(38.2693, $l['width'], .001);
        $this->assertSame(95, strlen($l['bits']));
        $this->assertGreaterThan(42, $b->layout('4680205441370', 'EAN13', 203, '70x100')['width']);
        try {
            $b->layout('4680205441370', 'EAN13', 203, '40x42');
            $this->fail();
        } catch (DomainException $e) {
            $this->assertStringContainsString('42.42', $e->getMessage());
        }
        $this->expectException(DomainException::class);
        $b->layout('4680205441371', 'EAN13', 300, '40x42');
    }

    public function test_inherited_or_wrong_variant_package_and_missing_codes_block_whole_set(): void
    {
        foreach (['inherited', 'wrong_characteristic', 'wrong_package', 'missing', 'invalid', 'reused_code'] as $case) {
            $data = $this->fixture();
            $r = &$data['lines'][1];
            if ($case === 'inherited') {
                $r['barcode']['origin'] = 'inherited';
            }if ($case === 'wrong_characteristic') {
                $r['barcode']['characteristic_key'] = $data['lines'][0]['characteristic_key'];
            }if ($case === 'wrong_package') {
                $r['barcode']['package_key'] = '00000000-0000-0000-0000-000000000000';
            }if ($case === 'missing') {
                unset($r['barcode']);
            }if ($case === 'invalid') {
                $r['barcode']['code'] = '2000000000016';
            }
            if ($case === 'reused_code') {
                $r['barcode']['code'] = $data['lines'][0]['barcode']['code'];
            }
            $data['exported_at'] = now()->addSeconds(-10 + array_search($case, ['inherited', 'wrong_characteristic', 'wrong_package', 'missing', 'invalid', 'reused_code']))->toIso8601String();
            $d = $this->doc($data);
            $p = app(LabelPreview::class)->inspect($d, null, '70x100', 203);
            $this->assertNotEmpty($p['rows'][1]['errors']);
            try {
                app(LabelPreview::class)->issue($d, null, $this->input($p));
                $this->fail($case);
            } catch (DomainException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }$this->assertDatabaseCount('product_label_batches', 0);
    }

    public function test_selected_rows_and_explicit_reprint_without_double_click_duplicate(): void
    {
        $data = $this->fixture();
        unset($data['lines'][1]['barcode']);
        $d = $this->doc($data);
        $p = app(LabelPreview::class)->inspect($d, null, '70x100', 203);
        $in = $this->input($p);
        $in['selected'] = ['1'];
        $b = app(LabelPreview::class)->issue($d, null, $in);
        $this->assertCount(1, $b->lines);
        $in['reprint_of'] = $b->id;
        $in['nonce'] = (string) Str::uuid();
        $repeat = app(LabelPreview::class)->issue($d, null, $in);
        $this->assertNotSame($b->id, $repeat->id);
        $this->assertSame($repeat->id, app(LabelPreview::class)->issue($d, null, $in)->id);
        $this->assertDatabaseCount('product_label_batches', 2);
    }

    public function test_changed_order_snapshot_rejects_preview_and_old_pdf(): void
    {
        $d = $this->doc();
        $p = app(LabelPreview::class)->inspect($d, null, '70x100', 203);
        $b = app(LabelPreview::class)->issue($d, null, $this->input($p));
        $this->completeBatch($b);
        $data = $this->fixture();
        $data['lines'][0]['quantity'] = 4;
        $data['exported_at'] = now()->toIso8601String();
        $this->doc($data);
        $this->get(route('product-labels.pdf', $b))->assertStatus(409);
        $this->expectException(DomainException::class);
        app(LabelPreview::class)->issue($d, null, $this->input($p));
    }

    public function test_sensitive_extra_fields_are_not_persisted(): void
    {
        $data = $this->fixture();
        $data['phone'] = 'sensitive';
        $data['lines'][0]['purchase_price'] = 1;
        $data['lines'][0]['barcode']['secret'] = 'x';
        $d = $this->doc($data);
        $raw = json_encode($d->snapshot);
        $this->assertStringNotContainsString('sensitive', $raw);
        $this->assertStringNotContainsString('purchase_price', $raw);
        $this->assertStringNotContainsString('secret', $raw);
    }

    public function test_long_text_requires_large_format_and_marking_is_never_guessed(): void
    {
        $data = $this->fixture();
        $data['lines'][0]['marking']['lines'] = ['Дополнительные подтверждённые сведения'];
        $d = $this->doc($data);
        $this->assertNotEmpty(app(LabelPreview::class)->inspect($d, null, '40x42', 300)['rows'][0]['errors']);
        $this->assertEmpty(app(LabelPreview::class)->inspect($d, null, '70x100', 203)['rows'][0]['errors']);
    }

    public function test_foreign_account_cannot_open_another_managers_pdf(): void
    {
        $d = $this->doc();
        $p = app(LabelPreview::class)->inspect($d, null, '70x100', 203);
        $b = app(LabelPreview::class)->issue($d, null, $this->input($p));
        $this->actingAs(User::factory()->create(['role' => 'manager', 'is_active' => true]));
        $this->get(route('product-labels.pdf', $b))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'client', 'is_active' => true]));
        $this->get(ProductLabels::getUrl())->assertForbidden();
    }

    public function test_bridge_only_reads_and_does_not_run_status_or_import_handlers(): void
    {
        $task = app(LabelOneCRead::class)->request(['number' => "МПУТ-000806'", 'from' => '2026-12-16', 'to' => '2026-12-16', 'organization' => $this->fixture()['organization_key']]);
        $this->assertSame(ODataReadTaskHandler::TYPE, $task->type);
        $this->assertNull($task->subject_id);
        $this->assertArrayNotHasKey('sync', $task->payload);
        $this->assertArrayNotHasKey('nomenclature', $task->payload);
        $line = app(ODataReadTaskHandler::class)->lines($task)[0];
        $this->assertStringStartsWith('get|label_orders|', $line);
        $this->assertStringContainsString("000806''", urldecode($line));
        $this->assertDatabaseCount('orders', 0);
        $meta = app(LabelOneCRead::class)->metadata();
        $this->assertSame('%24metadata?$format=atom', $meta->payload['queries']['label_metadata']);
    }

    public function test_crm_entry_matches_exact_ids_and_preserves_order_stock_status(): void
    {
        $data = $this->fixture();
        $d = $this->doc($data);
        $o = Order::create(['number' => 'SYNTHETIC-LABELS', 'status' => 'new', 'customer_name' => 'Demo', 'customer_phone' => '+375290000001', 'onec_order_guid' => $d->document_key]);
        $src = IntegrationSource::updateOrCreate(['code' => 'onec'], ['name' => '1C', 'is_active' => true]);
        $cat = Category::create(['name' => 'Дымоходы', 'slug' => 'labels']);
        foreach ($data['lines'] as $l) {
            $p = Product::create(['name' => $l['name'], 'sku' => $l['article'], 'slug' => 'label-'.$l['line_key'], 'category_id' => $cat->id, 'price' => 1]);
            $ip = IntegrationProduct::create(['integration_source_id' => $src->id, 'external_id' => $l['item_key'].'#'.$l['characteristic_key'], 'product_id' => $p->id, 'name' => $l['name']]);
            $o->items()->create(['product_id' => $p->id, 'integration_product_id' => $ip->id, 'product_name' => $l['name'], 'quantity' => $l['quantity'], 'price' => 1]);
        }
        $before = $o->fresh()->toArray();
        $p = app(LabelPreview::class)->inspect($d, $o, '70x100', 203);
        $this->assertEmpty($p['errors']);
        app(LabelPreview::class)->issue($d, $o, $this->input($p));
        $this->assertSame($before, $o->fresh()->toArray());
        Livewire::test(ViewOrder::class, ['record' => $o->id])->assertActionVisible('productLabels');
        $o->items()->first()->update(['quantity' => 2]);
        $new = app(LabelPreview::class)->inspect($d, $o, '70x100', 203);
        $this->assertNotEmpty($new['errors']);
        $this->assertNotSame($p['fingerprint'], $new['fingerprint']);
    }

    public function test_metadata_must_confirm_exact_registry_and_all_identity_fields(): void
    {
        $xml = file_get_contents(base_path('tests/Fixtures/product-labels/metadata.xml'));
        $schema = app(LabelOneCSchema::class)->discover($xml);
        $this->assertSame('InformationRegister_ШтрихкодыНоменклатуры', $schema['barcode_entity']);
        $this->expectException(DomainException::class);
        app(LabelOneCSchema::class)->discover(str_replace('Name="Упаковка_Key"', 'Name="ДругоеПоле"', $xml));
    }

    public function test_live_snapshot_tuple_mismatch_blocks_even_equal_name_and_quantity(): void
    {
        $data = $this->fixture();
        $d = $this->doc($data);
        $lines = array_map(fn ($l) => ['key' => $l['item_key'], 'characteristic' => $l['characteristic_key'], 'unit_key' => $l['package_key'], 'quantity' => $l['quantity']], $data['lines']);
        $lines[1]['characteristic'] = $lines[0]['characteristic'];
        OneCReference::create(['kind' => 'order', 'ref_key' => $d->document_key, 'description' => $data['number'], 'synced_at' => now(), 'data' => ['transfer' => ['lines' => $lines]]]);
        $this->assertEmpty(app(LabelPreview::class)->inspect($d, null, '70x100', 203)['errors']);
        $d->update(['source_task_id' => null]);
        $p = app(LabelPreview::class)->inspect($d, null, '70x100', 203);
        $this->assertNotEmpty($p['errors']);
        $this->post(route('product-labels.issue', $d), $this->input($p))->assertRedirect();
        $this->assertDatabaseCount('product_label_batches', 0);
    }

    public function test_download_pdf_contains_exact_media_boxes_and_five_pages(): void
    {
        $d = $this->doc();
        foreach ([['40x42', 300], ['70x100', 203]] as [$f,$dpi]) {
            $p = app(LabelPreview::class)->inspect($d, null, $f, $dpi);
            if ($f === '40x42') {
                $this->assertNotEmpty($p['rows'][0]['errors']); // Full importer details do not fit: never print a truncated label.
                $rows = $p['rows'];
                foreach ($rows as &$row) {
                    $row['text'] = ['ТЕСТ РАЗМЕРА, НЕ ДЛЯ ТОВАРА', $row['article']];
                }unset($row);
                $b = new ProductLabelBatch(['format' => $f, 'dpi' => $dpi, 'lines' => $rows]);
            } else {
                $b = app(LabelPreview::class)->issue($d, null, $this->input($p));
            }
            $pdf = app(LabelPdf::class)->render($b);
            preg_match_all('/\/Type\s*\/Page\b/', $pdf, $m);
            $this->assertCount(5, $m[0]);
            $this->assertStringContainsString($f === '40x42' ? '/MediaBox [0.000 0.000 113.386 119.055]' : '/MediaBox [0.000 0.000 198.425 283.465]', $pdf);
        }
    }

    public function test_exact_onec_barcode_is_read_for_characteristic_and_package_only(): void
    {
        $d = $this->fixture();
        $rows = [];
        $items = [];
        $chars = [];
        $packs = [];
        $codes = [];
        foreach ($d['lines'] as $l) {
            $rows[] = ['LineNumber' => $l['line_key'], 'Номенклатура_Key' => $l['item_key'], 'Характеристика_Key' => $l['characteristic_key'], 'Упаковка_Key' => $l['package_key'], 'Количество' => $l['quantity']];
            $items[] = ['Ref_Key' => $l['item_key'], 'Description' => $l['name'], 'НаименованиеПолное' => $l['name'].' (полное 1С)', 'Артикул' => 'TS.FIXTURE.'.$l['line_key'], 'DeletionMark' => false];
            $chars[] = ['Ref_Key' => $l['characteristic_key'], 'Description' => $l['variant']];
            $packs[] = ['Ref_Key' => $l['package_key'], 'Description' => 'шт', 'Числитель' => 1, 'Знаменатель' => 1, 'DeletionMark' => false];
            $codes[] = ['Номенклатура_Key' => $l['item_key'], 'Характеристика_Key' => $l['characteristic_key'], 'Упаковка_Key' => $l['package_key'], 'Штрихкод' => $l['barcode']['code'], 'ТипШтрихкода' => 'EAN13'];
        }
        // An inherited base barcode must not win when a variant has its own exact code.
        $wrong = $codes[1];
        $wrong['Характеристика_Key'] = '00000000-0000-0000-0000-000000000000';
        $wrong['Штрихкод'] = '0012345678905'; // Distinct base code; cross-owner collisions are tested separately.
        $codes[] = $wrong;
        $parts = ['label_orders' => [['Ref_Key' => $d['document_key'], 'Number' => $d['number'], 'Date' => $d['date'], 'DeletionMark' => false, 'Организация_Key' => $d['organization_key'], 'Товары' => $rows]], 'label_items' => $items, 'label_packages' => $packs, 'label_characteristics' => $chars, 'label_barcodes' => $codes];
        $task = OneCAgentTask::create(['type' => ODataReadTaskHandler::TYPE, 'title' => 'fixture labels', 'created_by' => auth()->id(), 'status' => 'done', 'finished_at' => now(), 'payload' => ['product_labels' => true, 'queries' => array_fill_keys(array_keys($parts), 'fixture'), 'parts' => array_fill_keys(array_keys($parts), ['code' => 200])]]);
        foreach ($parts as $name => $values) {
            Storage::disk('local')->put(ODataReadTaskHandler::file($task, $name), json_encode(['value' => $values]));
        }
        $read = app(LabelOneCRead::class)->fromTask($task);
        $this->assertSame('4680205441370', $read['lines'][0]['barcode']['code']);
        $this->assertSame($d['lines'][0]['name'].' (полное 1С)', $read['lines'][0]['name']);
        $this->assertSame('2000000000015', $read['lines'][1]['barcode']['code']);
        $this->assertFalse($read['lines'][0]['marking']['confirmed']);
        $this->assertSame(2, $read['lines'][1]['quantity']);
        $doc = $this->doc($read);
        $preview = app(LabelPreview::class)->inspect($doc, null, '70x100', 203);
        $this->assertNotEmpty($preview['rows'][0]['errors']); // No manufacturer passport: printing still blocked.
        Storage::disk('local')->put(ODataReadTaskHandler::file($task, 'label_barcodes'), json_encode(['value' => $codes, 'odata.nextLink' => 'page2']));
        $this->expectException(DomainException::class);
        app(LabelOneCRead::class)->fromTask($task);
    }

    public function test_old_export_requires_refresh_and_cannot_replace_newer_snapshot(): void
    {
        $d = $this->doc();
        $data = $this->fixture();
        $data['exported_at'] = now()->subDay()->toIso8601String();
        try {
            $this->doc($data);
            $this->fail();
        } catch (DomainException $e) {
            $this->assertStringContainsString('старый', $e->getMessage());
        }
        $data['document_key'] = 'dddddddd-0000-0000-0000-000000000099';
        $old = $this->doc($data);
        $this->assertNotEmpty(app(LabelPreview::class)->inspect($old, null, '70x100', 203)['errors']);
    }

    public function test_printed_marking_groups_country_and_avoids_repeated_values(): void
    {
        $d = $this->doc();
        $p = app(LabelPreview::class)->inspect($d, null, '70x100', 203);
        $text = implode(' ', $p['rows'][0]['text']);
        $this->assertSame(1, substr_count($text, 'СанБизнесГруп'));
        $this->assertSame(1, substr_count($text, 'Россия'));
        $this->assertStringNotContainsString('По тестовому паспорту', $text);
        $this->assertStringContainsString('ИНН DEMO-INN', $text);
        $this->assertStringContainsString('УНП DEMO-UNP', $text);
        $this->assertStringContainsString('Гарантия: 12 месяцев', $text);
        $this->assertSame(1, substr_count($text, 'D150'));
        $this->assertStringContainsString('Гарантия', $text);
        $this->assertStringNotContainsString('Срок службы', $text);
        $this->assertStringNotContainsString('Утилизация', $text);
        $this->assertStringNotContainsString('Стандарт:', $text);
        $this->assertStringNotContainsString('Применение и безопасность', $text);
        $this->assertStringNotContainsString('EAC', $text);
    }

    public function test_upload_entry_deduplicates_and_requires_manager_review(): void
    {
        $file = UploadedFile::fake()->createWithContent('labels.json', json_encode($this->fixture(), JSON_UNESCAPED_UNICODE));
        $this->post(route('product-labels.upload'), ['export' => $file, 'reviewed' => 1])->assertRedirect();
        $this->post(route('product-labels.upload'), ['export' => $file, 'reviewed' => 1])->assertRedirect();
        $this->assertDatabaseCount('product_label_documents', 1);
        $this->assertDatabaseCount('orders', 0);
        $this->post(route('product-labels.upload'), ['export' => $file])->assertSessionHasErrors('reviewed');
    }

    public function test_local_only_requisites_are_not_presented_as_synchronized_onec_data(): void
    {
        $data = $this->fixture();
        unset($data['lines'][0]['marking']['origin']);
        $d = $this->doc($data);
        $p = app(LabelPreview::class)->inspect($d, null, '70x100', 203);
        $this->assertNotEmpty($p['rows'][0]['errors']);
        $data['exported_at'] = now()->toIso8601String();
        $data['lines'][0]['marking']['origin'] = 'onec_nomenclature';
        $data['lines'][0]['marking']['fields']['importer_address'] = 'Обновлено в тестовой 1С';
        $d = $this->doc($data);
        $p = app(LabelPreview::class)->inspect($d, null, '70x100', 203);
        $this->assertEmpty($p['rows'][0]['errors']);
        $b = app(LabelPreview::class)->issue($d, null, $this->input($p));
        $data['exported_at'] = now()->addSecond()->toIso8601String();
        $this->travel(2)->seconds();
        $data['lines'][0]['marking']['fields']['importer_address'] = 'Ещё одно изменение в 1С';
        $this->doc($data);
        $this->get(route('product-labels.pdf', $b))->assertStatus(409);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_compact_warranty_and_tax_ids_are_only_confirmed_onec_values(): void
    {
        $line = $this->fixture()['lines'][0];
        $line['marking']['fields']['warranty'] = '';
        $r = app(LabelMarking::class)->resolve($line);
        $this->assertContains('Не заполнено: Гарантия.', $r['errors']);
        $this->assertStringNotContainsString('12 месяцев', implode(' ', $r['print']));
        $line['marking']['fields']['warranty'] = '24 месяца';
        $line['marking']['fields']['manufacturer_tax_id'] = '0012345678';
        $r = app(LabelMarking::class)->resolve($line);
        $this->assertStringContainsString('Гарантия: 24 месяца', implode(' ', $r['print']));
        $this->assertStringContainsString('ИНН 0012345678', implode(' ', $r['print']));
        $this->assertSame('Тестовый паспорт', $r['fields']['standard']);
        $this->assertStringNotContainsString('Стандарт:', implode(' ', $r['print']));
    }

    public function test_compact_full_requisites_still_do_not_fit_small_label_at_300_or_600_dpi(): void
    {
        $l = $this->fixture()['lines'][0];
        $l['marking']['lines'] = app(LabelMarking::class)->resolve($l)['print'];
        foreach ([300, 600] as $dpi) {
            $b = app(LabelBarcode::class)->layout($l['barcode']['code'], 'EAN13', $dpi, '40x42');
            try {
                app(LabelPdf::class)->textLines($l, '40x42', $b);
                $this->fail('Full requisites must not be clipped or overlap the barcode.');
            } catch (DomainException $e) {
                $this->assertStringContainsString('70 × 100', $e->getMessage());
            }
        }
    }
}
