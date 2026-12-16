<?php

namespace Tests\Feature;

use App\Filament\Pages\ProductLabels;
use App\Models\OneCAgentTask;
use App\Models\User;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use App\Services\ProductLabels\LabelDocument;
use App\Services\ProductLabels\LabelOneCBarcodes;
use App\Services\ProductLabels\LabelOneCRead;
use App\Services\ProductLabels\LabelOneCSchema;
use App\Services\ProductLabels\LabelPreview;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\LabelOneCFixture;
use Tests\TestCase;

class LabelOneCBarcodesTest extends TestCase
{
    use LabelOneCFixture,RefreshDatabase;

    private const ITEM = 'bbd2cbb7-1f62-11e9-bad6-1c1b0d1de7c2';

    private const ZERO = '00000000-0000-0000-0000-000000000000';

    private const UNIT = 'aaaaaaaa-0000-0000-0000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function xml(): string
    {
        return file_get_contents(base_path('tests/Fixtures/product-labels/metadata.xml'));
    }

    private function meta(?string $xml = null): OneCAgentTask
    {
        $t = OneCAgentTask::create(['type' => 'odata_read', 'title' => 'metadata fixture', 'status' => OneCAgentTask::DONE, 'created_by' => auth()->id(), 'finished_at' => now(), 'payload' => ['product_labels' => true, 'queries' => ['label_metadata' => '%24metadata?$format=atom'], 'parts' => ['label_metadata' => ['code' => 200]]]]);
        Storage::disk('local')->put(ODataReadTaskHandler::file($t, 'label_metadata'), $xml ?? $this->xml());

        return $t;
    }

    private function code(string $field = 'Упаковка_Key'): array
    {
        return ['Номенклатура_Key' => self::ITEM, 'Характеристика_Key' => self::ZERO, $field => self::UNIT, 'Штрихкод' => '4680205441370', 'ТипШтрихкода' => 'EAN13'];
    }

    private function respond(OneCAgentTask $t, array $rows, int $code = 200): OneCAgentTask
    {
        $p = $t->payload;
        $p['parts'] = ['label_items' => ['code' => 200], 'label_barcodes' => ['code' => $code]];
        $t->update(['status' => OneCAgentTask::SENDING, 'payload' => $p]);
        Storage::disk('local')->put(ODataReadTaskHandler::file($t, 'label_items'), json_encode(['value' => [['Ref_Key' => self::ITEM, 'Description' => 'Труба L1000 ТМ-Р 430-0.5 D150', 'Артикул' => 'TS.FRT.TRB.0150.83374', 'DeletionMark' => false]]]));
        Storage::disk('local')->put(ODataReadTaskHandler::file($t, 'label_barcodes'), json_encode(['value' => $rows]));

        return app(OneCAgentTasks::class)->finish($t, ['ok' => true]);
    }

    public function test_manager_entry_point_reads_exact_d150_tuple_without_xls_or_business_writes(): void
    {
        $m = $this->meta();
        $in = ['item_key' => self::ITEM, 'metadata' => $m->id];
        $this->post(route('product-labels.read-barcodes'), $in)->assertRedirect();
        $t = OneCAgentTask::where('payload->label_barcode_check', true)->firstOrFail();
        $this->post(route('product-labels.read-barcodes'), $in)->assertRedirect();
        $this->assertSame(1, OneCAgentTask::where('payload->label_barcode_check', true)->count());
        $decoded = rawurldecode($t->payload['queries']['label_barcodes']);
        $this->assertStringContainsString('InformationRegister_ШтрихкодыНоменклатуры', $decoded);
        $this->assertStringContainsString(self::ITEM, $decoded);
        $this->assertArrayNotHasKey('sync', $t->payload);
        $this->assertArrayNotHasKey('price', $t->payload);
        $t = $this->respond($t, [$this->code()]);
        $r = app(LabelOneCBarcodes::class)->result($t);
        $this->assertSame('4680205441370', $r['rows'][0]['Штрихкод']);
        $this->assertSame(self::UNIT, $r['rows'][0]['Упаковка_Key']);
        $this->assertFalse($r['ambiguous']);
        $this->get(ProductLabels::getUrl(['task' => $t->id]))->assertOk()->assertSee('Штрихкоды из базы 1С')->assertSee('4680205441370')->assertSee('TS.FRT.TRB.0150.83374');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('product_label_documents', 0);
        $this->assertDatabaseCount('product_label_batches', 0);
        Mail::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_document_barcodes_never_substitute_for_unpublished_master_registry(): void
    {
        $xml = str_replace('InformationRegister_ШтрихкодыНоменклатуры', 'Document_ПриобретениеТоваровУслуг_ШтрихкодыУпаковок', $this->xml());
        $m = $this->meta($xml);
        $this->post(route('product-labels.read-barcodes'), ['item_key' => self::ITEM, 'metadata' => $m->id])->assertSessionHasErrors('labels')->assertSessionHas('label_barcode_error');
        $this->get(ProductLabels::getUrl())->assertOk()->assertSee('Чтение штрихкодов не подтверждено')->assertSee('Администратор 1С должен проверить');
        $this->assertSame(0, OneCAgentTask::where('payload->label_barcode_check', true)->count());
    }

    public function test_metadata_unit_alias_is_read_from_schema_not_guessed(): void
    {
        $xml = str_replace('Упаковка_Key', 'ЕдиницаИзмерения_Key', $this->xml());
        $m = $this->meta($xml);
        $t = app(LabelOneCBarcodes::class)->request(self::ITEM, $m);
        $this->assertSame('ЕдиницаИзмерения_Key', $t->payload['label_barcode_schema']['unit_field']);
        $t = $this->respond($t, [$this->code('ЕдиницаИзмерения_Key')]);
        $r = app(LabelOneCBarcodes::class)->result($t);
        $this->assertSame(self::UNIT, $r['rows'][0]['Упаковка_Key']);
        $this->assertSame('ЕдиницаИзмерения_Key', $r['rows'][0]['source_unit_field']);
    }

    public function test_successful_task_with_http_404_is_not_a_successful_barcode_read(): void
    {
        $t = app(LabelOneCBarcodes::class)->request(self::ITEM, $this->meta());
        $t = $this->respond($t, [], 404);
        $this->assertSame(OneCAgentTask::DONE, $t->status);
        $this->get(ProductLabels::getUrl(['task' => $t->id]))->assertOk()->assertSee('Чтение штрихкодов не подтверждено')->assertDontSee('Штрихкоды из базы 1С');
        $this->assertDatabaseCount('product_label_batches', 0);
    }

    public function test_missing_type_is_not_fabricated_and_leading_zero_is_preserved(): void
    {
        $xml = str_replace('<Property Name="ТипШтрихкода"/>', '', $this->xml());
        $t = app(LabelOneCBarcodes::class)->request(self::ITEM, $this->meta($xml));
        $row = $this->code();
        unset($row['ТипШтрихкода']);
        $row['Штрихкод'] = '0012345678905';
        $t = $this->respond($t, [$row]);
        $r = app(LabelOneCBarcodes::class)->result($t);
        $this->assertSame('0012345678905', $r['rows'][0]['Штрихкод']);
        $this->assertNull($r['rows'][0]['ТипШтрихкода']);
        $this->get(ProductLabels::getUrl(['task' => $t->id]))->assertSee('тип не угадывается');
    }

    public function test_multiple_codes_are_visible_and_not_silently_selected(): void
    {
        $t = app(LabelOneCBarcodes::class)->request(self::ITEM, $this->meta());
        $a = $this->code();
        $b = $a;
        $b['Штрихкод'] = '0012345678905';
        $t = $this->respond($t, [$a, $b]);
        $this->assertTrue(app(LabelOneCBarcodes::class)->result($t)['ambiguous']);
        $this->get(ProductLabels::getUrl(['task' => $t->id]))->assertSee('код для печати автоматически не выбран');
    }

    public function test_same_code_on_different_characteristics_is_rejected(): void
    {
        $schema = app(LabelOneCSchema::class)->discover($this->xml())['barcode_schema'];
        $a = $this->code();
        $b = $a;
        $b['Характеристика_Key'] = 'cccccccc-0000-0000-0000-000000000002';
        $this->expectException(DomainException::class);
        app(LabelOneCBarcodes::class)->normalize(['value' => [$a, $b]], $schema);
    }

    public function test_partial_paged_registry_is_rejected(): void
    {
        $schema = app(LabelOneCSchema::class)->discover($this->xml())['barcode_schema'];
        $this->expectException(DomainException::class);
        app(LabelOneCBarcodes::class)->normalize(['value' => [$this->code()], '@odata.nextLink' => 'next'], $schema);
    }

    public function test_ambiguous_unit_columns_are_rejected(): void
    {
        $xml = str_replace('<Property Name="Упаковка_Key"/>', '<Property Name="Упаковка_Key"/><Property Name="ЕдиницаИзмерения_Key"/>', $this->xml());
        $this->expectException(DomainException::class);
        app(LabelOneCSchema::class)->discover($xml);
    }

    public function test_other_operators_metadata_is_not_accepted(): void
    {
        $m = $this->meta();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $this->post(route('product-labels.read-barcodes'), ['item_key' => self::ITEM, 'metadata' => $m->id])->assertForbidden();
    }

    public function test_foreign_item_in_agent_response_is_rejected(): void
    {
        $t = app(LabelOneCBarcodes::class)->request(self::ITEM, $this->meta());
        $r = $this->code();
        $r['Номенклатура_Key'] = 'bbbbbbbb-0000-0000-0000-000000000002';
        $t = $this->respond($t, [$r]);
        $this->expectException(DomainException::class);
        app(LabelOneCBarcodes::class)->result($t);
    }

    public function test_order_preview_and_reverification_keep_published_unit_schema(): void
    {
        $d = json_decode(file_get_contents(base_path('tests/Fixtures/product-labels/order.json')), true);
        $d['exported_at'] = now()->toIso8601String();
        $src = $this->nativeSource($d);
        $payload = $src->payload;
        $payload['label_barcode_schema'] = ['entity' => 'InformationRegister_ШтрихкодыНоменклатуры', 'unit_field' => 'ЕдиницаИзмерения_Key', 'type_field' => 'ТипШтрихкода'];
        $src->update(['payload' => $payload]);
        $p = ODataReadTaskHandler::part($src, 'label_barcodes')['json'];
        foreach ($p['value'] as &$r) {
            $r['ЕдиницаИзмерения_Key'] = $r['Упаковка_Key'];
            unset($r['Упаковка_Key']);
        }unset($r);
        Storage::disk('local')->put(ODataReadTaskHandler::file($src, 'label_barcodes'), json_encode($p));
        $native = app(LabelOneCRead::class)->fromTask($src);
        $doc = app(LabelDocument::class)->save($native, $src);
        $preview = app(LabelPreview::class)->inspect($doc, null, '70x100', 203);
        $b = app(LabelPreview::class)->issue($doc, null, ['fingerprint' => $preview['fingerprint'], 'selected' => ['1'], 'format' => '70x100', 'dpi' => 203, 'nonce' => (string) Str::uuid()]);
        $this->assertSame('ЕдиницаИзмерения_Key', OneCAgentTask::find($b->verification_task_id)->payload['label_barcode_schema']['unit_field']);
        $this->completeBatch($b);
        $this->get(route('product-labels.pdf', $b))->assertOk();
    }
}
