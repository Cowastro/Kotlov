<?php

namespace Tests\Feature;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Category;
use App\Models\IntegrationProduct;
use App\Models\IntegrationSource;
use App\Models\OneCAgentTask;
use App\Models\OneCItem;
use App\Models\OneCReference;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Integrations\OneCBridge\ODataReadTaskHandler;
use App\Services\Integrations\OneCBridge\OneCOrderImport;
use App\Services\Integrations\OneCBridge\OneCReferences;
use App\Services\Shipping\EvropochtaOrderShipment;
use App\Services\Shipping\EvropochtaRecipient;
use DomainException;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class OneCOrderImportTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'bbbbbbbb-0000-0000-0000-000000000806';

    private const ITEM = 'aaaaaaaa-0000-0000-0000-000000000806';

    private const UNIT = 'aaaaaaaa-0000-0000-0000-000000000001';

    private const CURRENCY = 'aaaaaaaa-0000-0000-0000-000000000002';

    private OneCReference $ref;

    private Product $product;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.sms_by.enabled' => true, 'services.sms_by.token' => 'fixture-only', 'services.sms_by.alphaname_id' => '42']);
        Http::preventStrayRequests();
        Queue::fake();
        Mail::fake();
        Notification::fake();
        Storage::fake('local');
        $this->manager = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($this->manager);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        IntegrationSource::updateOrCreate(['code' => 'onec'], ['name' => '1C', 'is_active' => true]);
        $cat = Category::create(['slug' => 'fixture-806', 'name' => 'Сигнализаторы']);
        $this->product = Product::create(['category_id' => $cat->id, 'slug' => 'fixture-gas', 'name' => 'Сигнализатор ЗОРД-УГС-02', 'sku' => 'FIXTURE-806', 'price' => 999]);
        OneCItem::create(['ref_key' => self::ITEM, 'description' => 'Сигнализатор загазованности ЗОРД-УГС-02 (CO+CH)', 'product_id' => $this->product->id, 'unit_key' => self::UNIT, 'stock_on_hand' => 7, 'stock_reserved' => 3]);
        OneCReference::create(['kind' => 'unit', 'ref_key' => self::UNIT, 'description' => 'шт.', 'synced_at' => now()]);
        OneCReference::create(['kind' => 'currency', 'ref_key' => self::CURRENCY, 'description' => 'Белорусский рубль', 'code' => '933', 'synced_at' => now()]);
        $doc = $this->document();
        IntegrationProduct::create(['integration_source_id' => IntegrationSource::where('code', 'onec')->value('id'), 'external_id' => self::ITEM, 'product_id' => $this->product->id, 'name' => $this->product->name, 'match_status' => 'matched']);
        $this->ref = OneCReference::create(['kind' => 'order', 'ref_key' => self::KEY, 'description' => 'МПУТ-000806', 'code' => '2026-12-10T13:27:49', 'synced_at' => now(),
            'data' => ['sum' => 85, 'posted' => true, 'status' => 'КВыполнению', 'items' => [[self::ITEM, 1, 85]], 'transfer' => OneCOrderImport::snapshot($doc)]]);
    }

    private function document(): array
    {
        return ['Ref_Key' => self::KEY, 'Number' => 'МПУТ-000806', 'Date' => '2026-12-10T13:27:49', 'Posted' => true, 'DeletionMark' => false, 'Статус' => 'КВыполнению',
            'ЦенаВключаетНДС' => true, 'Валюта_Key' => self::CURRENCY, 'СуммаДокумента' => 85,
            'Комментарий' => "80290000001 Тестов Иван Иванович\nг. Тестовск, Примерная 10",
            'Товары' => [['Номенклатура_Key' => self::ITEM, 'Количество' => 1, 'Цена' => 85, 'Сумма' => 85, 'Упаковка_Key' => self::UNIT]]];
    }

    private function input(): array
    {
        return ['reference' => self::KEY, 'fingerprint' => app(OneCOrderImport::class)->fingerprint($this->ref->fresh()), 'customer_phone' => '+375 29 000-00-01',
            'customer_name' => 'Тестов Иван Иванович', 'delivery_address' => 'г. Тестовск, Примерная 10', 'delivery_type' => 'evropochta', 'payment_type' => 'evropochta_cod', 'reviewed' => true];
    }

    public static function permittedRoles(): array
    {
        return [['admin'], ['manager'], ['sales_manager']];
    }

    #[DataProvider('permittedRoles')]
    public function test_authorized_creator_imports_806_through_orders_action_and_repeat_opens_same_order(string $role): void
    {
        $this->manager = User::factory()->create(['role' => $role, 'is_active' => true]);
        $this->actingAs($this->manager);
        $this->assertSame($role === 'admin', OrderResource::canCreate());
        $source = $this->ref->fresh()->toArray();
        $stock = OneCItem::first()->toArray();
        $page = Livewire::test(ListOrders::class)->assertActionVisible('importOneCOrder')
            ->mountAction('importOneCOrder')->setActionData($this->input())->callMountedAction()->assertHasNoActionErrors();
        $order = Order::sole();
        $page->assertRedirect('/admin/orders/'.$order->id);
        $this->assertSame(self::KEY, $order->onec_order_guid);
        $this->assertSame('processing', $order->status);
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame('+375 29 000-00-01', $order->customer_phone);
        $this->assertSame('Тестов Иван Иванович', $order->customer_name);
        $this->assertSame('85.00', $order->total);
        $this->assertSame(1, $order->items()->sole()->quantity);
        $this->assertSame('85.00', $order->items()->sole()->price);
        $this->assertSame($this->product->id, $order->items()->sole()->product_id);
        $this->assertNull($order->evropochta_tracking_number);
        $this->assertNull($order->evropochta_quote);
        $this->assertNotEmpty(EvropochtaRecipient::defaults($order)['receiver_phone_number']);
        $this->assertNotNull(app(EvropochtaOrderShipment::class)->unavailableReason($order));
        $this->assertSame($this->document()['Комментарий'], $order->comment);
        Livewire::test(ViewOrder::class, ['record' => $order->id])->assertSee('Оформить Европочту')->assertSee('МПУТ-000806')->assertDontSee('нет в 1С — нажмите');
        Livewire::test(ListOrders::class)->mountAction('importOneCOrder')->setActionData(['reference' => self::KEY])
            ->callMountedAction()->assertHasNoActionErrors()->assertRedirect('/admin/orders/'.$order->id);
        $this->assertSame(1, Order::count());
        $this->assertSame($source, $this->ref->fresh()->toArray());
        $this->assertSame($stock, OneCItem::first()->toArray());
        $this->assertDatabaseCount('onec_agent_tasks', 0);
        $this->assertDatabaseCount('order_status_sms', 0);
        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_comment_prefill_uses_normalized_phone_name_and_address_and_leaves_multiple_numbers_for_review(): void
    {
        $p = app(OneCOrderImport::class)->preview($this->ref);
        $this->assertSame('+375 29 000-00-01', $p['customer_phone']);
        $this->assertSame('Тестов Иван Иванович', $p['customer_name']);
        $this->assertSame('г. Тестовск, Примерная 10', $p['delivery_address']);
        $d = $this->ref->data;
        $d['transfer']['comment'] .= "\n+375 (44) 000-00-02";
        $this->ref->update(['data' => $d]);
        $p = app(OneCOrderImport::class)->preview($this->ref->fresh());
        $this->assertSame('', $p['customer_phone']);
        $this->assertCount(2, $p['phones']);
    }

    public function test_source_changed_after_review_is_rejected_without_writes(): void
    {
        $input = $this->input();
        $d = $this->ref->data;
        $d['transfer']['comment'] .= ' updated';
        $this->ref->update(['data' => $d]);
        try {
            app(OneCOrderImport::class)->create(self::KEY, $input);
            $this->fail('Stale review accepted');
        } catch (DomainException $e) {
            $this->assertStringContainsString('обновился', $e->getMessage());
        }
        $this->assertDatabaseCount('orders', 0);
    }

    public static function invalidSources(): array
    {
        return array_map(fn ($v) => [$v], ['old', 'deleted', 'closed', 'unposted', 'legacy', 'currency', 'unit', 'fraction', 'total', 'rounding', 'characteristic', 'mapping', 'website', 'ignored']);
    }

    #[DataProvider('invalidSources')]
    public function test_invalid_or_incomplete_sources_do_not_create_orders(string $case): void
    {
        $input = $this->input();
        $d = $this->ref->data;
        switch ($case) {
            case 'website': $d['client_number'] = 'kotlov-ORD-2026-0010';
                break;
            case 'ignored': IntegrationProduct::query()->update(['match_status' => 'ignored']);
                break;
            case 'old':$this->ref->synced_at = now()->subHours(3);
                break;
            case 'deleted':$this->ref->deletion_mark = true;
                break;
            case 'closed':$d['status'] = 'Закрыт';
                break;
            case 'unposted':$d['posted'] = false;
                break;
            case 'legacy':unset($d['transfer']);
                break;
            case 'currency':OneCReference::where('kind', 'currency')->update(['code' => '840', 'description' => 'USD']);
                break;
            case 'unit':OneCReference::where('kind', 'unit')->update(['description' => 'упак']);
                break;
            case 'fraction':$d['transfer']['lines'][0]['quantity'] = 1.5;
                break;
            case 'total':$d['sum'] = 90;
                break;
            case 'rounding':$d['transfer']['lines'][0]['quantity'] = 3;
                break;
            case 'characteristic':$d['transfer']['lines'][0]['characteristic'] = 'cccccccc-0000-0000-0000-000000000001';
                break;
            case 'mapping':OneCItem::query()->update(['product_id' => null]);
                IntegrationProduct::query()->update(['product_id' => null]);
                break;
        }
        $this->ref->data = $d;
        $this->ref->save();
        try {
            app(OneCOrderImport::class)->create(self::KEY, $input);
            $this->fail('Invalid source accepted: '.$case);
        } catch (DomainException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('onec_agent_tasks', 0);
        Http::assertNothingSent();
    }

    public function test_reading_real_odata_shape_keeps_transfer_fields_but_no_extra_personal_fields(): void
    {
        $doc = $this->document();
        $doc['СекретноеПоле'] = 'never copy';
        $task = OneCAgentTask::create(['type' => 'odata_read', 'title' => 'fixture', 'status' => 'done', 'payload' => ['queries' => ['orders_1' => 'fixture'], 'parts' => ['orders_1' => ['code' => 200]]]]);
        Storage::disk('local')->put(ODataReadTaskHandler::file($task, 'orders_1'), json_encode(['value' => [$doc]]));
        app(OneCReferences::class)->importOrders($task);
        $p = app(OneCOrderImport::class)->preview($this->ref->fresh());
        $this->assertSame(85.0, $p['total']);
        $this->assertSame('+375 29 000-00-01', $p['customer_phone']);
        $this->assertArrayNotHasKey('СекретноеПоле', $this->ref->fresh()->data['transfer']);
        $net = $doc;
        $net['ЦенаВключаетНДС'] = false;
        $net['Товары'][0]['Сумма'] = 70;
        $net['Товары'][0]['СуммаНДС'] = 14;
        $this->assertSame(84.0, OneCOrderImport::snapshot($net)['lines'][0]['gross']);
    }

    public function test_imported_phone_is_used_by_the_existing_status_sms_path_on_later_explicit_status_change(): void
    {
        $order = app(OneCOrderImport::class)->create(self::KEY, $this->input());
        $order->update(['status' => 'shipped']);
        $this->assertSame('shipped', $order->statusSms()->sole()->order_status);
        $this->assertSame('+375 29 000-00-01', $order->fresh()->customer_phone);
        Http::assertNothingSent();
    }

    public function test_client_and_inactive_staff_cannot_import_even_through_service(): void
    {
        foreach ([['role' => 'client', 'is_active' => true], ['role' => 'supplier', 'is_active' => true], ['role' => 'manager', 'is_active' => false], ['role' => 'sales_manager', 'is_active' => false], ['role' => 'client', 'is_active' => false, 'service_key' => 'fixture-import-denied']] as $attributes) {
            $this->actingAs(User::factory()->create($attributes));
            try {
                app(OneCOrderImport::class)->create(self::KEY, $this->input());
                $this->fail('Unauthorized import');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        $this->assertDatabaseCount('orders', 0);
    }
}
