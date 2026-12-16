<?php

namespace Tests\Feature;

use App\Filament\Resources\OneCItems\Pages\ListOneCItems;
use App\Models\OneCAgentTask;
use App\Models\OneCItem;
use App\Models\User;
use App\Services\Integrations\OneCBridge\ItemRequisitesTaskHandler;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use App\Services\Integrations\OneCBridge\OneCItemRequisites;
use App\Services\Integrations\OneCBridge\OneCReferences;
use App\Services\ProductLabels\FerritLabels;
use App\Services\ProductLabels\LabelLibrary;
use App\Services\ProductLabels\LabelOneCFields;
use Illuminate\Support\Facades\File;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class OneCItemRequisitesTest extends TestCase
{
    use RefreshDatabase;

    private const ITEM = 'bbbbbbbb-0000-0000-0000-000000000001';

    private const OLD = 'aaaaaaaa-0000-0000-0000-000000000001';

    private const MAKER = 'aaaaaaaa-0000-0000-0000-000000000002';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Storage::fake('local');
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        OneCItem::create(['ref_key' => self::ITEM, 'article' => 'TS.DEMO', 'description' => 'DEMO pipe', 'is_folder' => false, 'deletion_mark' => false]);
    }

    private function row(): array
    {
        return ['Ref_Key' => self::ITEM, 'DataVersion' => 'AAAAAAAB', 'Description' => 'DEMO pipe', 'Артикул' => 'TS.DEMO', 'IsFolder' => false, 'DeletionMark' => false,
            'Производитель_Key' => self::OLD, 'СтранаПроисхождения_Key' => OneCReferences::ZERO, 'ПроизводительИмпортерКонтрагент_Key' => OneCReferences::ZERO,
            'Производитель' => ['Ref_Key' => self::OLD, 'Description' => 'РФ', 'DeletionMark' => false],
            'СтранаПроисхождения' => ['Ref_Key' => OneCReferences::ZERO, 'Description' => 'Wrong zero reference', 'DeletionMark' => false]];
    }

    private function read(?array $row = null): OneCAgentTask
    {
        $task = app(OneCItemRequisites::class)->read([self::ITEM], auth()->user());
        app(OneCAgentTasks::class)->claimNext(['odata_read'], 24);
        app(ODataReadTaskHandler::class)->storePart($task, 'requisite_items', 200, json_encode(['value' => [$row ?? $this->row()]]));
        app(ODataReadTaskHandler::class)->storePart($task, 'manufacturers', 200, json_encode(['value' => [
            ['Ref_Key' => self::OLD, 'Description' => 'РФ', 'DeletionMark' => false],
            ['Ref_Key' => self::MAKER, 'Description' => 'DEMO manufacturer', 'DeletionMark' => false],
        ]]));

        return app(OneCAgentTasks::class)->finish($task->fresh(), ['ok' => true]);
    }

    public function test_manager_reviews_label_fields_and_writes_only_empty_native_references(): void
    {
        $old = storage_path();
        $dir = $old.'/framework/testing/labels-'.Str::uuid();
        $doc = (string) Str::uuid();
        $maker = 'a536a9db-2495-11e9-b256-1c1b0d1de7c2';
        $country = '09e8f4fd-09b8-11e9-bad6-1c1b0d1de7c2';
        $seller = '77cefcd6-2470-11e9-bad6-1c1b0d1de7c2';
        $profile = [
            'document' => $doc, 'line' => '42', 'item' => (string) Str::uuid(), 'org' => FerritLabels::ORG, 'maker' => $maker,
            'country' => $country, 'seller' => $seller, 'factory' => (string) Str::uuid(), 'inn' => 'demo', 'unp' => 'demo',
            'source' => 'https://example.test/430', 'compact' => ['maker_name' => 'demo', 'seller_name' => 'demo',
                'factory' => 'demo', 'seller' => 'demo', 'address' => 'demo', 'office' => 'demo'],
        ];
        try {
            File::ensureDirectoryExists($dir.'/app/private/label-parties');
            app()->useStoragePath($dir);
            File::put(storage_path('app/private/label-parties/'.$doc.'.json'), json_encode($profile));
            app(LabelOneCFields::class)->saveMap(array_fill_keys(['manufacturer', 'country', 'importer'], ['kind' => 'native']));
            $row = array_replace($this->row(), [
                'Parent_Key' => FerritLabels::GROUP, 'Артикул' => 'TS.DEMO.001',
                'Description' => 'Конус Термо 430-0.5/430 D100', 'НаименованиеПолное' => 'Конус Термо 430-0.5/430 D100, РФ',
                'Производитель_Key' => $maker, 'Производитель' => ['Ref_Key' => $maker, 'Description' => 'demo', 'DeletionMark' => false],
                'ИспользоватьУпаковки' => false,
            ]);
            $service = app(FerritLabels::class);
            $other = array_replace($row, ['ПроизводительИмпортерКонтрагент_Key' => self::OLD]);
            self::assertSame(['country'], array_column($service->changes($other, $profile), 'field'));
            self::assertSame([], $service->changes(array_replace($other, ['СтранаПроисхождения_Key' => $country]), $profile));
            self::assertSame([], $service->changes(array_replace($row, ['СтранаПроисхождения_Key' => $country, 'ПроизводительИмпортерКонтрагент_Key' => $seller]), $profile));
            $read = app(OneCItemRequisites::class)->read([self::ITEM], auth()->user(), null, true);
            app(OneCAgentTasks::class)->claimNext(['odata_read'], 25);
            $parts = ['manufacturers' => [], 'requisite_items' => [$row], 'label_codes_0' => [[
                'Номенклатура_Key' => self::ITEM, 'Упаковка_Key' => OneCReferences::ZERO, 'Характеристика_Key' => OneCReferences::ZERO, 'Штрихкод' => '4006381333931',
            ]]];
            foreach ($parts as $name => $rows) {
                app(ODataReadTaskHandler::class)->storePart($read, $name, 200, json_encode(['value' => $rows]));
            }
            app(OneCAgentTasks::class)->finish($read->fresh(), ['ok' => true]);
            $record = OneCItem::where('ref_key', self::ITEM)->sole();
            $page = Livewire::test(ListOneCItems::class);
            self::assertNull($service->prepare($record, $service->template())['warning']);
            $page->mountTableBulkAction('assignManufacturer', [$record])->assertTableBulkActionMounted('assignManufacturer');
            $page->setTableBulkActionData(['reviewed' => true])->callMountedTableBulkAction()->assertHasNoTableBulkActionErrors();
            $task = OneCAgentTask::where('type', ItemRequisitesTaskHandler::TYPE)->sole();
            self::assertSame(['country', 'importer'], array_column($task->payload['changes'], 'field'));
            self::assertSame('label_contract|1', app(ItemRequisitesTaskHandler::class)->lines($task)[0]);
            $p = app(LabelLibrary::class)->bindings($doc, FerritLabels::ORG, [['item_key' => self::ITEM]]);
            self::assertSame('4006381333931', $p['additional_lines'][0]['code']);
            self::assertSame('12 мес. (продавец)', $p['additional_lines'][0]['warranty']);
            $this->assertDatabaseCount('orders', 0);
        } finally {
            app()->useStoragePath($old);
            File::deleteDirectory($dir);
        }
    }

    public function test_manager_reads_native_fields_reviews_selection_and_duplicate_click_queues_one_cas(): void
    {
        $read = $this->read();
        $this->assertSame(OneCAgentTask::DONE, $read->status);
        $record = OneCItem::where('ref_key', self::ITEM)->sole();
        $this->assertSame('РФ', data_get($record->native_requisites, 'fields.manufacturer.name'));
        $this->assertSame('', data_get($record->native_requisites, 'fields.country.name'));
        Livewire::test(ListOneCItems::class)->assertOk()->assertSee('Изготовитель 1С')->filterTable('requisite_quality', 'country')->assertCanSeeTableRecords([$record]);
        $page = Livewire::test(ListOneCItems::class);
        $page->mountTableBulkAction('assignManufacturer', [$record]);
        $page->assertTableBulkActionMounted('assignManufacturer');
        $nonce = (string) Str::uuid();
        $service = app(OneCItemRequisites::class);
        $page->setTableBulkActionData(['mode' => 'maker', 'manufacturer' => self::MAKER, 'proof' => 'Confirmed DEMO passport', 'replace' => true, 'reviewed' => true, 'nonce' => $nonce])->callMountedTableBulkAction()->assertHasNoTableBulkActionErrors();
        $result = ['tasks' => [OneCAgentTask::where('type', ItemRequisitesTaskHandler::TYPE)->sole()]];
        $again = $service->assignManufacturer([self::ITEM], self::MAKER, 'Confirmed DEMO passport', true, $nonce, auth()->user());
        $task = $result['tasks'][0];
        $this->assertSame($task->id, $again['tasks'][0]->id);
        $this->assertSame(self::OLD, $task->payload['changes'][0]['expected']);
        $this->assertNull(app(OneCAgentTasks::class)->claimNext([ItemRequisitesTaskHandler::TYPE], 23));
        $this->assertSame($task->id, app(OneCAgentTasks::class)->claimNext([ItemRequisitesTaskHandler::TYPE], 24)->id);
        $row = $this->row();
        $row['Производитель_Key'] = self::MAKER;
        $row['DataVersion'] = 'AAAAAAAC';
        app(ODataReadTaskHandler::class)->storePart($task, 'label_item_readback', 200, json_encode(['value' => [$row]]));
        $done = app(OneCAgentTasks::class)->finish($task->fresh(), ['ok' => true]);
        $this->assertSame(OneCAgentTask::DONE, $done->status);
        $this->assertArrayHasKey('refresh_task_id', $done->payload);
        $this->assertSame(self::OLD, data_get($record->fresh()->native_requisites, 'fields.manufacturer.key'), 'UI cache waits for a new full read');
        $this->assertDatabaseCount('orders', 0);
        Mail::assertNothingSent();
    }

    public function test_incomplete_read_does_not_replace_cache_and_nonempty_maker_needs_explicit_review(): void
    {
        $read = $this->read();
        $record = OneCItem::where('ref_key', self::ITEM)->sole();
        $before = $record->native_requisites;
        $row = $this->row();
        unset($row['ПроизводительИмпортерКонтрагент_Key']);
        $bad = $this->read($row);
        $this->assertSame(OneCAgentTask::FAILED, $bad->status);
        $this->assertSame($before, $record->fresh()->native_requisites);
        $this->assertSame($read->id, $record->fresh()->requisites_task_id);
        try {
            app(OneCItemRequisites::class)->assignManufacturer([self::ITEM], self::MAKER, 'DEMO proof', false, (string) Str::uuid(), auth()->user());
            $this->fail('Existing manufacturer replacement requires explicit review');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Подтвердите', $e->getMessage());
        }
        $this->assertDatabaseCount('onec_agent_tasks', 2);
    }
}
