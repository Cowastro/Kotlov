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
        $page->setTableBulkActionData(['manufacturer' => self::MAKER, 'proof' => 'Confirmed DEMO passport', 'replace' => true, 'reviewed' => true, 'nonce' => $nonce])->callMountedTableBulkAction()->assertHasNoTableBulkActionErrors();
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
