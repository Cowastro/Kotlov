<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Orders\Schemas\OrderInfolist;
use App\Models\Category;
use App\Models\CrmCounterparty;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\OneCAgentTask;
use App\Models\OneCAgentToken;
use App\Models\OneCOrderProfile;
use App\Models\OneCReference;
use App\Models\OneCSupplierOrder;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\Integrations\OneCBridge\OneCAgentTasks;
use App\Services\Integrations\OneCBridge\OneCOrderJourney;
use App\Services\Integrations\OneCBridge\OneCOrderProfiles;
use App\Services\Integrations\OneCBridge\OneCSupplierOrderExport;
use App\Services\Integrations\OneCBridge\OneCSupplierOrderStates;
use App\Services\Integrations\OneCBridge\SupplierOrderTaskHandler;
use App\Services\Orders\OrderItemFulfillmentPicker;
use App\Services\Orders\OrderWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class OneCSupplierOrderTest extends TestCase
{
    use RefreshDatabase;

    private const ITEM = 'adcaedcf-5146-11ea-a246-1c1b0d1de7c2';

    private const ORG = 'c5322188-0f48-11e9-bad6-1c1b0d1de7c2';

    private const COUNTERPARTY = 'cccccccc-0000-0000-0000-000000000001';

    private const PARTNER = 'cccccccc-0000-0000-0000-0000000000aa';

    private const CONTRACT = 'dddddddd-0000-0000-0000-000000000001';

    private const VAT20 = 'dd2c0701-8b4a-11ed-a689-1c1b0d1de7c2';

    /** A supplier order of СанБизнесГруп as 1C gives it. */
    private function sample(): array
    {
        return ['Ref_Key' => 'f5d08765-0000-0000-0000-000000000655', 'DataVersion' => 'X', 'Number' => '00УТ-000655', 'Date' => '2026-11-20T15:43:26',
            'Posted' => true, 'DeletionMark' => false, 'Партнер_Key' => '78154467-0000-0000-0000-000000000001', 'Контрагент_Key' => '53bd873c-0000-0000-0000-000000000001',
            'Организация_Key' => self::ORG, 'Склад_Key' => 'c532218f-0f48-11e9-bad6-1c1b0d1de7c2', 'Валюта_Key' => '11867b41-09b8-11e9-bad6-1c1b0d1de7c2',
            'Договор_Key' => '99999999-0000-0000-0000-000000000001', 'ЦенаВключаетНДС' => false, 'Статус' => 'Закрыт', 'СуммаДокумента' => 1.2,
            'НалогообложениеНДС' => 'ПродажаОблагаетсяНДС', 'ХозяйственнаяОперация' => 'ЗакупкаУПоставщика', 'ПорядокРасчетов' => 'ПоДоговорамКонтрагентов',
            'ДатаСогласования' => '2026-11-20T00:00:00', 'ЖелаемаяДатаПоступления' => '0001-01-01T00:00:00', 'ДатаПоступления' => '2026-11-24T00:00:00', 'Комментарий' => 'старый', 'ИдентификаторПлатежа' => 'ЗП2611', 'МаксимальныйКодСтроки' => '1',
            'Товары' => [['LineNumber' => '1', 'Номенклатура_Key' => 'ffffffff-0000-0000-0000-000000000001', 'Количество' => 1, 'Цена' => 1,
                'СтавкаНДС_Key' => self::VAT20, 'ВидЦеныПоставщика_Key' => 'eeeeeeee-0000-0000-0000-000000000001', 'КодСтроки' => 1, 'Отменено' => false, 'ДатаПоступления' => '2026-11-24T00:00:00']],
            'ЭтапыГрафикаОплаты' => [['LineNumber' => '1', 'ВариантОплаты' => 'КредитПослеПоступления', 'ВариантОтсчета' => 'ОтДатыЗаказа',
                'ДатаПлатежа' => '2026-11-20T00:00:00', 'ПроцентПлатежа' => 100, 'СуммаПлатежа' => 1.2]]];
    }

    public function test_the_lines_bought_from_a_supplier_become_a_1c_supplier_order(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $source = IntegrationSource::query()->updateOrCreate(['code' => 'onec'], ['name' => '1C', 'is_active' => true]);
        $category = Category::query()->firstOrCreate(['slug' => 'obogrev'], ['name' => 'Обогрев', 'is_active' => true]);
        $card = Product::query()->create(['category_id' => $category->id, 'name' => 'Ballu BEC/EMT-2000', 'slug' => 'ballu', 'sku' => 'KOTLOV-000878', 'price' => 210]);
        IntegrationProduct::query()->create(['integration_source_id' => $source->id, 'external_id' => self::ITEM, 'external_code' => 'УТ-00000878',
            'name' => 'Конвектор Ballu BEC/EMT-2000', 'price' => 0, 'product_id' => $card->id, 'match_status' => 'matched']);
        $crm = CrmCounterparty::query()->create(['name' => 'Поставщик-тест', 'type' => 'organization', 'classification' => 'supplier', 'unp' => '100000002']);
        $supplier = Supplier::query()->create(['code' => 'test-supplier', 'name' => 'Поставщик-тест', 'crm_counterparty_id' => $crm->id, 'is_active' => true]);
        SupplierProduct::query()->create(['supplier_id' => $supplier->id, 'product_id' => $card->id,
            'supplier_article' => 'BALLU-878', 'price' => 168, 'price_byn' => 168, 'currency' => 'BYN', 'match_confidence' => 'official_source']);
        foreach ([['counterparty', self::COUNTERPARTY, 'Поставщик-тест ООО', self::PARTNER, '100000002', []],
            ['contract', self::CONTRACT, 'Договор 1', self::PARTNER, null, ['Контрагент_Key' => self::COUNTERPARTY, 'Организация_Key' => self::ORG]],
            ['vat_rate', self::VAT20, '20%', null, null, []]] as [$kind, $key, $name, $owner, $inn, $data]) {
            OneCReference::query()->create(['kind' => $kind, 'ref_key' => $key, 'description' => $name, 'owner_key' => $owner, 'inn' => $inn, 'data' => $data]);
        }
        $profile = app(OneCOrderProfiles::class)->fromTemplate($this->sample(), 'Закупка СанБизнесГруп', OneCOrderProfile::RETAIL, OneCOrderProfile::SUPPLIER_ORDER);
        $this->assertSame(OneCOrderProfile::SUPPLIER_ORDER, $profile->document);

        $order = (new Order)->forceFill(['number' => 'K-7007', 'status' => 'confirmed', 'customer_name' => 'Тестов Иван', 'customer_phone' => '+375 29 000-11-22',
            'delivery_type' => 'pickup', 'subtotal' => 210, 'total' => 210, 'onec_order_number' => 'МПУТ-000800']);
        $order->save();
        $item = OrderItem::query()->create(['order_id' => $order->id, 'product_id' => $card->id, 'product_name' => $card->name, 'price' => 210, 'quantity' => 1, 'total' => 210,
            'pricing_type' => 'retail', 'fulfillment_route' => 'supplier_purchase', 'fulfillment_supplier_id' => $supplier->id, 'supply_delivery_days' => 5, 'fulfillment_confirmed_at' => now(), 'fulfillment_confirmed_by' => $admin->id]);
        $this->assertSame(168.0, OrderInfolist::assignmentPrice($item, 'supplier_purchase', $supplier->id));
        $this->assertNull(OrderInfolist::assignmentPrice($item, 'supplier_purchase', 0));
        $workflow = app(OrderWorkflow::class);
        $this->assertSame('Поставщик-тест — создайте заказ поставщику в 1С.', $workflow->blocker($order->fresh()));
        try {
            $workflow->advance($order->fresh(), $admin);
            $this->fail('Закупка должна блокировать переход.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('создайте заказ поставщику', $exception->getMessage());
        }
        $this->assertSame('confirmed', $order->fresh()->status);
        $order->refresh();
        $this->actingAs($admin);

        $other = Supplier::create(['code' => 'second-supplier', 'name' => 'Второй поставщик', 'is_active' => true]);
        $second = $item->replicate();
        $second->fulfillment_supplier_id = $other->id;
        $second->save();
        $item->update(['fulfillment_availability_status' => 'ordered']);
        $order->refresh();
        $display = app(\App\Services\Orders\OrderItemAvailabilityDisplay::class);
        $this->assertSame('Заказано у поставщика', $display->label($item));
        $this->assertSame('info', $display->color($item));
        $this->assertFalse($order->availabilityConfirmedForAllItems());
        $this->assertNotContains($item->id, $order->managementSummary()['problem_item_ids']['availability_unknown']);
        $this->assertNotContains($item->id, $order->managementSummary()['problem_item_ids']['no_stock']);
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('Заказано у поставщика')
            ->assertSee('Заказ поставщику в 1С')
            ->mountAction('onecSupplierOrders', ['supplierId' => $supplier->id])
            ->assertActionDataSet(['send' => ['s'.$supplier->id => true]])
            ->assertDontSee('Отправить заказ этому поставщику');
        $second->delete();
        $order->refresh();
        $this->assertFalse(OneCSupplierOrder::where('order_id', $order->id)->exists());

        // The order shows what to do next in 1C, and the list finds it among «нужно заказать у поставщика».
        $journey = app(OneCOrderJourney::class);
        $this->assertSame('Поставщик-тест — создайте заказ поставщику в 1С.', $journey->next($order));
        $steps = collect($journey->steps($order))->keyBy('title');
        $this->assertSame('done', $steps['Товары связаны с 1С']['state']);
        $this->assertSame('todo', $steps['Заказы поставщикам в 1С']['state']);
        $this->assertSame('Поставщик-тест: не заказан', $steps['Заказы поставщикам в 1С']['detail']);
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('Состояние в 1С')
            ->assertSee('Проверьте поставщиков и договоры')
            ->assertSeeHtml('data-order-next-action="onecSupplierOrders"')
            ->assertDontSee('Этапы по 1С');
        $this->assertStringNotContainsString('Создать заказ в 1С', $journey->render($order)->toHtml());
        $listed = fn (): array => tap(Livewire::test(ListOrders::class), fn ($p) => $p->filterTable('onec_order', 'supplier_todo'))
            ->instance()->getTableRecords()->pluck('id')->all();
        $this->assertSame([$order->id], $listed());
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionVisible('onecSupplierOrders')->assertActionHasLabel('onecSupplierOrders', 'Поставщикам в 1С: 0 из 1')
            ->mountAction('onecSupplierOrders')
            ->assertActionDataSet(['counterparty.s'.$supplier->id => self::COUNTERPARTY, 'contract.s'.$supplier->id => self::CONTRACT, 'send.s'.$supplier->id => true])
            ->assertDontSee('Отправить заказ этому поставщику')
            ->set('mountedActions.0.data.send', [])
            ->callMountedAction()->assertHasNoActionErrors()->assertNotified('В очереди агента 1С: Поставщик-тест');

        $task = OneCAgentTask::query()->where('type', 'onec_supplier_order')->sole();
        $this->assertStringContainsString('ждём создания', $workflow->blocker($order->fresh()));
        $statusPage = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSeeHtml('wire:poll.15s.visible="refreshSupplierOrderStatus"');
        $body = $task->payload['body'];
        $this->assertSame(self::COUNTERPARTY, $body['Контрагент_Key']);
        $this->assertSame(self::PARTNER, $body['Партнер_Key']);
        $this->assertSame(self::CONTRACT, $body['Договор_Key']);
        $this->assertSame('ЗакупкаУПоставщика', $body['ХозяйственнаяОперация']);
        $this->assertSame('Под заказ клиента kotlov.by №K-7007 (1С: МПУТ-000800)', $body['Комментарий']);
        $this->assertArrayNotHasKey('ИдентификаторПлатежа', $body);
        $this->assertEquals(140, $body['Товары'][0]['Цена']);
        $this->assertEquals(168, $body['Товары'][0]['СуммаСНДС']);
        $this->assertSame(self::ITEM, $body['Товары'][0]['Номенклатура_Key']);
        $this->assertArrayNotHasKey('ВидЦеныПоставщика_Key', $body['Товары'][0]);
        // The goods come in 5 days (the supplier's delivery time of the line).
        $arrive = now('Europe/Minsk')->startOfDay()->addDays(5)->format('Y-m-d\TH:i:s');
        $this->assertSame($arrive, $body['ЖелаемаяДатаПоступления']);
        $this->assertSame($arrive, $body['ДатаПоступления']);
        $this->assertSame($arrive, $body['Товары'][0]['ДатаПоступления']);
        $this->assertEquals(168, $body['ЭтапыГрафикаОплаты'][0]['СуммаПлатежа']);

        $task->update(['payload' => array_replace($task->payload, ['find' => 'legacy-comment-equality-search'])]);
        $protocol = app(SupplierOrderTaskHandler::class)->lines($task->fresh());
        $search = rawurldecode(collect($protocol)->first(fn ($line) => str_starts_with($line, 'find|')));
        $this->assertStringContainsString("like(Комментарий,'Под заказ клиента kotlov.by №K-7007')", $search);
        $this->assertStringNotContainsString('Комментарий eq', $search);

        [, $key] = OneCAgentToken::issue('test', $admin->id);
        $agent = fn (string $v) => $this->withHeaders(['Authorization' => 'Bearer '.$key, 'X-Kotlov-Agent' => $v]);
        $agent('5')->get('/1c/agent/tasks/next')->assertOk()->assertSee('none');
        $lines = explode("\n", trim($agent('6')->get('/1c/agent/tasks/next')->assertOk()->getContent()));
        $this->assertSame(['task|'.$task->id.'|onec_supplier_order', 'entity|Document_ЗаказПоставщику'], array_slice($lines, 0, 2));
        $agent('6')->post('/1c/agent/tasks/'.$task->id.'/result', ['ok' => '1', 'document_number' => '00УТ-000700',
            'document_key' => 'abcdabcd-0000-0000-0000-000000000700', 'existed' => '0'])->assertOk();
        $record = OneCSupplierOrder::query()->sole();
        $this->assertSame('00УТ-000700', $record->onec_order_number);
        $statusPage->call('refreshSupplierOrderStatus')
            ->assertSee('Заказ поставщику в 1С 00УТ-000700')
            ->assertSee('Поставщик-тест · Заказ отправлен в 1С · 00УТ-000700 · ожидает проведения')
            ->assertDontSeeHtml('wire:poll.15s.visible="refreshSupplierOrderStatus"');
        $this->assertStringContainsString('проведите заказ поставщику', $workflow->blocker($order->fresh()));
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertActionHasLabel('onecSupplierOrders', 'Поставщикам в 1С: 1 из 1')
            ->assertDontSeeHtml('data-order-next-action="onecSupplierOrders"')
            ->assertSee('Поставщик-тест · Заказ отправлен в 1С · 00УТ-000700 · ожидает проведения');

        $supplier->update(['crm_counterparty_id' => null]);
        $export = app(OneCSupplierOrderExport::class);
        $this->assertNull($export->groups($order->fresh())[$supplier->id]['counterparty']);
        $record->update(['onec_posted' => true]);
        $this->assertSame(self::COUNTERPARTY, $export->groups($order->fresh())[$supplier->id]['counterparty']?->ref_key);
        $this->assertSame(self::CONTRACT, $export->singleContract(self::COUNTERPARTY, self::ORG));
        $this->assertNull($export->singleContract(self::COUNTERPARTY, self::ITEM));
        $another = OneCReference::where('kind', 'contract')->where('ref_key', self::CONTRACT)->firstOrFail()->replicate();
        $another->ref_key = self::ITEM;
        $another->save();
        $this->assertNull($export->singleContract(self::COUNTERPARTY, self::ORG));
        $another->delete();
        $supplier->update(['crm_counterparty_id' => $crm->id]);
        $this->assertStringContainsString('ждём проверки состава документа', $workflow->blocker($order->fresh()));
        Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertDontSeeHtml('data-order-next-action="onecSupplierOrders"')
            ->assertSee('Проведён')
            ->assertDontSee('Поставщик-тест · Заказ отправлен в 1С · 00УТ-000700 · проведён');
        $this->assertSame([], $listed());
        $this->assertStringStartsWith('Поставщик-тест: 00УТ-000700', collect($journey->steps($order->fresh()))->keyBy('title')['Заказы поставщикам в 1С']['detail']);

        // The accountant posts it: the site sees it at the next check.
        $record->update(['status' => OneCSupplierOrder::FAILED]);
        $checkPage = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('Проверить проведение в 1С')
            ->assertDontSee('Проведено в 1С')
            ->call('checkOneCDocuments')->assertSuccessful();
        $check = OneCAgentTask::query()->findOrFail($checkPage->get('documentCheckTaskId'));
        $checkPage->call('checkOneCDocuments')->assertSet('documentCheckTaskId', $check->id);
        $this->assertTrue($check->payload['interactive']);
        $this->assertSame(2, count($check->payload['queries']));
        $agent('6')->get('/1c/agent/tasks/next')->assertOk();
        $this->call('POST', '/1c/agent/tasks/'.$check->id.'/part?name=supplier_orders_'.$record->id.'&code=200', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$key,
            'HTTP_X_KOTLOV_AGENT' => '6', 'CONTENT_TYPE' => 'application/octet-stream'],
            json_encode(['value' => [['Ref_Key' => 'abcdabcd-0000-0000-0000-000000000700', 'Number' => '00УТ-000700', 'Posted' => true,
                'DeletionMark' => false, 'Статус' => 'Закрыт', 'Контрагент_Key' => self::COUNTERPARTY, 'Товары' => $body['Товары']]]], JSON_UNESCAPED_UNICODE))->assertOk();
        $this->call('POST', '/1c/agent/tasks/'.$check->id.'/part?name=supplier_states_1&code=200', [], [], [],
            ['HTTP_AUTHORIZATION' => 'Bearer '.$key, 'HTTP_X_KOTLOV_AGENT' => '6', 'CONTENT_TYPE' => 'application/octet-stream'],
            json_encode(['value' => [['Заказ' => $record->onec_order_guid, 'Состояние' => 'ОжидаетсяПоступление']]], JSON_UNESCAPED_UNICODE))->assertOk();
        $agent('6')->post('/1c/agent/tasks/'.$check->id.'/result', ['ok' => '1'])->assertOk();
        $this->assertTrue($record->fresh()->onec_posted);
        $this->assertSame(OneCSupplierOrder::CREATED, $record->fresh()->status);
        app(SupplierOrderTaskHandler::class)
            ->finished($task->fresh(), ['ok' => false, 'data' => []]);
        $this->assertSame(OneCSupplierOrder::CREATED, $record->fresh()->status);
        $this->assertNull($workflow->blocker($order->fresh()));
        $states = app(OneCSupplierOrderStates::class);
        $this->assertArrayHasKey('supplier_states_1', $check->payload['queries']);
        $this->assertStringContainsString("Заказ_Key eq guid'", rawurldecode($check->payload['queries']['supplier_states_1']));
        $this->assertSame('ОжидаетсяПоступление', $record->fresh()->onec_state);
        $this->assertStringContainsString('Ожидается поступление', $journey->render($order->fresh())->toHtml());
        $states->apply([['Заказ' => $record->onec_order_guid, 'Состояние' => 'Закрыт']], now()->subHour());
        $this->assertSame('ОжидаетсяПоступление', $record->fresh()->onec_state);
        $checkPage->call('refreshOneCDocuments')->assertSet('documentCheckTaskId', null)
            ->assertNotified('Проверка 1С завершена')
            ->assertSeeHtml('data-order-next-action="advanceWorkflow"')
            ->assertDontSee('Нажмите «Передать в исполнение».')
            ->assertDontSee('Сначала подтвердите заказ и нажмите «Передать в исполнение».');
        $nextStep = str($checkPage->html())->after('Следующий шаг')->before('order-deal__facts')->toString();
        $this->assertSame(1, substr_count($nextStep, 'Передать в исполнение'));
        $this->assertStringNotContainsString('Заказ отправлен в 1С', $nextStep);
        $item = $order->items()->sole();
        $item->update(['quantity' => 2]);
        $this->assertStringContainsString('сверьте позиции и количество', $workflow->blocker($order->fresh()));
        $item->update(['quantity' => 1]);
        $workflow->advance($order->fresh(), $admin);
        $this->assertSame('processing', $order->fresh()->status);
        $processingPage = Livewire::test(ViewOrder::class, ['record' => $order->getRouteKey()]);
        $nextStep = str($processingPage->html())->after('Следующий шаг')->before('order-deal__facts')->toString();
        $this->assertStringNotContainsString('Заказ отправлен в 1С', $nextStep);
    }

    public function test_unknown_purchase_price_uses_one_ruble_only_in_an_unposted_supplier_draft(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin);
        $category = Category::firstOrCreate(['slug' => 'placeholder-test'], ['name' => 'Test']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Fenix test', 'slug' => 'fenix-test', 'sku' => 'FENIX-TEST', 'price' => 4200]);
        $source = IntegrationSource::updateOrCreate(['code' => 'onec'], ['name' => '1C', 'is_active' => true]);
        IntegrationProduct::create(['integration_source_id' => $source->id, 'external_id' => self::ITEM,
            'product_id' => $product->id, 'name' => $product->name, 'match_status' => 'matched']);
        $supplier = Supplier::create(['code' => 'placeholder-test', 'name' => 'Поставщик без цены', 'is_active' => true]);
        OneCReference::create(['kind' => 'counterparty', 'ref_key' => self::COUNTERPARTY, 'description' => $supplier->name]);
        OneCReference::create(['kind' => 'vat_rate', 'ref_key' => self::VAT20, 'description' => '20%']);
        $profile = app(OneCOrderProfiles::class)->fromTemplate($this->sample(), 'Test', OneCOrderProfile::RETAIL, OneCOrderProfile::SUPPLIER_ORDER);
        $order = Order::create(['number' => 'K-UNKNOWN', 'status' => 'confirmed', 'customer_name' => 'Test', 'customer_phone' => '+375291110000',
            'subtotal' => 8400, 'total' => 8400, 'delivery_type' => 'pickup']);
        $item = OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'quantity' => 2, 'price' => 4200, 'total' => 8400, 'fulfillment_route' => 'supplier_purchase',
            'fulfillment_supplier_id' => $supplier->id, 'fulfillment_availability_status' => 'ordered',
            'fulfillment_confirmed_at' => now(), 'fulfillment_confirmed_by' => $admin->id]);
        $export = app(OneCSupplierOrderExport::class);
        $group = $export->groups($order)[$supplier->id];
        $this->assertNull($group['lines'][0]['purchase_price']);
        $this->assertTrue($group['lines'][0]['price_is_placeholder']);
        $this->assertEquals(2, $group['total']);
        $this->assertSame([], $export->problems($group, $profile, self::COUNTERPARTY));
        $page = Livewire::test(ViewOrder::class, ['record' => $order->id])
            ->assertActionVisible('onecSupplierOrders')->mountAction('onecSupplierOrders')
            ->assertActionMounted('onecSupplierOrders');
        $preview = collect($page->instance()->getMountedAction()->getSchema(\Filament\Schemas\Schema::make($page->instance()))->getFlatComponents())
            ->filter(fn ($component): bool => $component instanceof \Filament\Forms\Components\Placeholder)
            ->map(fn ($component): string => (string) $component->getContent())->implode(' ');
        $this->assertStringContainsString('1,00 BYN с НДС · условная цена', $preview);

        foreach ([true, false] as $pricesWithVat) {
            $body = $export->body($order, $group, $profile, self::COUNTERPARTY, null, $pricesWithVat);
            $this->assertFalse($body['Posted']);
            $this->assertEquals(2, $body['Товары'][0]['СуммаСНДС']);
            $this->assertEquals(2, $body['СуммаДокумента']);
            $this->assertEquals(2, $body['ЭтапыГрафикаОплаты'][0]['СуммаПлатежа']);
            $this->assertStringContainsString('Условная цена 1 BYN с НДС за единицу', $body['Комментарий']);
            $this->assertStringContainsString('перед проведением', $body['Комментарий']);
        }
        $task = $export->enqueue($order, $supplier->id, ['profile_id' => $profile->id, 'counterparty' => self::COUNTERPARTY, 'prices_with_vat' => true], $admin);
        $this->assertFalse($task->payload['body']['Posted']);
        $this->assertEquals(2, $task->payload['body']['СуммаДокумента']);
        $this->assertNull($item->fresh()->fulfillment_purchase_price);
        $this->assertNull($item->fresh()->supply_purchase_price);
        $this->assertNull(OrderInfolist::assignmentPrice($item->fresh(), 'supplier_purchase', $supplier->id));
        $this->assertEquals(8400, $order->fresh()->total);

        $item->update(['fulfillment_purchase_price' => 1]);
        $known = $export->groups($order->fresh())[$supplier->id];
        $this->assertFalse($known['lines'][0]['price_is_placeholder']);
        $knownBody = $export->body($order, $known, $profile, self::COUNTERPARTY, null, false);
        $this->assertEquals(2.4, $knownBody['СуммаДокумента']);
        $this->assertStringNotContainsString('Условная цена', $knownBody['Комментарий']);
    }

    public function test_zero_own_stock_prefers_external_supplier_and_preserves_a_confirmed_purchase(): void
    {
        $item = new OrderItem(['quantity' => 1, 'supply_supplier_id' => 34]);
        $offers = [
            34 => ['own' => true, 'quantity' => 0, 'price' => 170],
            19 => ['own' => false, 'quantity' => 56, 'price' => 168],
        ];
        $picker = app(OrderItemFulfillmentPicker::class);
        $defaults = $picker->defaults($item, $offers);
        $this->assertSame(19, $defaults['supplier_id']);
        $this->assertSame('supplier_purchase', $defaults['fulfillment_route']);
        $this->assertSame(168, $defaults['purchase_price']);

        $item->forceFill(['fulfillment_route' => 'supplier_purchase', 'fulfillment_supplier_id' => 19,
            'fulfillment_purchase_price' => 168, 'fulfillment_confirmed_at' => now()]);
        $offers[34]['quantity'] = 5;
        $this->assertSame(19, $picker->defaults($item, $offers)['supplier_id']);
    }

    public function test_supplier_document_search_escapes_literal_pattern_characters(): void
    {
        $path = OneCSupplierOrderExport::findPath(self::COUNTERPARTY, "K_10%[1]'", 'Full_10%');
        $filter = rawurldecode($path);
        $this->assertStringContainsString("like(Комментарий,'Под заказ клиента kotlov.by №K[_]10[%][[]1]''')", $filter);
        $this->assertStringContainsString("like(Комментарий,'Full[_]10[%]')", $filter);
        $this->assertStringContainsString("Контрагент_Key eq guid'".self::COUNTERPARTY."' and DeletionMark eq false", $filter);
    }

    public function test_interactive_document_check_precedes_background_tasks(): void
    {
        $background = OneCAgentTask::query()->create(['type' => 'odata_read', 'status' => 'queued', 'title' => 'Background']);
        $scheduled = OneCAgentTask::query()->create(['type' => 'doc_status', 'status' => 'queued', 'title' => 'Scheduled',
            'payload' => ['interactive' => false, 'queries' => []]]);
        $manual = OneCAgentTask::query()->create(['type' => 'doc_status', 'status' => 'queued', 'title' => 'Manual',
            'payload' => ['interactive' => true, 'queries' => []]]);
        $tasks = app(OneCAgentTasks::class);
        $this->assertSame($manual->id, $tasks->claimNext(null, 20)->id);
        $this->assertSame('queued', $background->fresh()->status);
        $this->assertSame('queued', $scheduled->fresh()->status);
        $this->assertSame($background->id, $tasks->claimNext(null, 20)->id);
    }
}
