<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\PublicAiSelectionRun;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Services\BoilerRoomKitBuilder;
use App\Services\PublicAiProductSelection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class BoilerRoomKitTest extends TestCase
{
    use RefreshDatabase;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->supplier = Supplier::query()->create(['code' => 'kit-supplier', 'name' => 'Поставщик', 'is_active' => true]);
        $this->catalog();
    }

    public function test_wall_hung_gas_boiler_gets_only_a_chimney_of_its_brand_because_pump_and_tank_are_built_in(): void
    {
        $boiler = $this->item('nastennye-gazovye', 'Газовый котёл BAXI ECO Nova 24F настенный двухконтурный', 1890, 'BAXI');
        $this->selectorReturns($boiler);

        $kit = app(BoilerRoomKitBuilder::class)->build($this->input(['area' => 100, 'fuel' => 'gas', 'hot_water' => 'combi']));

        $this->assertSame(10, $kit['power_kw']);
        $variant = $kit['variants'][0];
        $this->assertSame(['Котёл', 'Коаксиальный дымоход 60/100'], array_column($variant['items'], 'role'));
        $this->assertStringContainsString('BAXI', $variant['items'][1]['name'], 'Chimney of the boiler brand wins over the universal one.');
        $this->assertSame(1890.0 + 160.0, $variant['equipment_total']);
        $this->assertNull($variant['install_from']);
        $this->assertNull($variant['total_from']);
        $this->assertTrue($variant['can_add_all']);

        // 150 m² with radiators ≈ 195 l of water — more than the built-in 8 l tank covers.
        $bigger = app(BoilerRoomKitBuilder::class)->build($this->input(['area' => 150, 'fuel' => 'gas', 'hot_water' => 'combi']));
        $this->assertContains('Расширительный бак', array_column($bigger['variants'][0]['items'], 'role'));
        $this->assertNotContains('Циркуляционный насос', array_column($bigger['variants'][0]['items'], 'role'));
    }

    public function test_floor_standing_gas_boiler_gets_piping_parts_a_boiler_with_its_own_chimney_gets_none_and_kits_are_labelled_by_price(): void
    {
        $zhitomir = $this->item('gazovye', 'Житомир Котел АДГВ-15СН двухконтурный', 2142);
        $ariston = $this->item('gazovye', 'Газовый котёл Ariston Cares XC 18 FF в комплекте с дымоходом', 1500);
        $this->mock(PublicAiProductSelection::class)->shouldReceive('recommend')->andReturn(['products' => [
            $this->payload($zhitomir, 'optimal'), $this->payload($ariston, 'economy'),
        ]]);

        $kit = app(BoilerRoomKitBuilder::class)->build($this->input(['area' => 100, 'fuel' => 'gas', 'hot_water' => 'combi']));

        [$cheap, $dear] = $kit['variants'];
        $this->assertSame(['Эконом', 'Оптимум'], [$cheap['label'], $dear['label']]);
        $this->assertSame(['Котёл'], array_column($cheap['items'], 'role'), 'Ariston: built-in pump/tank, chimney in the box.');
        $this->assertSame('Уже входит в комплект котла.', $cheap['notes'][0]['text']);
        $roles = array_column($dear['items'], 'role');
        $this->assertContains('Циркуляционный насос', $roles);
        $this->assertContains('Группа безопасности котла', $roles);
        $this->assertNotContains('Коаксиальный дымоход 60/100', $roles);
        $this->assertSame('/podbor-dymohoda', $dear['notes'][0]['url']);
    }

    public function test_solid_fuel_house_gets_tank_pump_safety_mixing_group_separator_and_cylinder_with_installation_from(): void
    {
        Setting::set(BoilerRoomKitBuilder::INSTALL_SETTING.'solid', '1500');
        $boiler = $this->item('tverdotoplivnye', 'Котёл твердотопливный Тепловъ 25 кВт напольный', 2400);
        $this->selectorReturns($boiler);

        $kit = app(BoilerRoomKitBuilder::class)->build($this->input([
            'area' => 200, 'floors' => 2, 'fuel' => 'solid', 'hot_water' => 'cylinder', 'heating' => 'mixed',
        ]));

        $this->assertSame(24, $kit['power_kw']);
        $variant = $kit['variants'][0];
        $roles = array_column($variant['items'], 'role');
        $this->assertSame([
            'Котёл', 'Расширительный бак', 'Циркуляционный насос', 'Группа безопасности котла',
            'Смесительная группа тёплого пола', 'Гидрострелка', 'Бойлер косвенного нагрева', 'Группа безопасности бойлера',
        ], $roles);
        $names = array_column($variant['items'], 'name', 'role');
        $this->assertStringContainsString('VT50', $names['Расширительный бак'], '24 кВт × 17 л × 12% ≈ 49 л → the smallest tank of at least that.');
        $this->assertStringContainsString('25-60', $names['Циркуляционный насос']);
        $this->assertStringContainsString('до 50 кВт', $names['Группа безопасности котла']);
        $this->assertStringContainsString('150', $names['Бойлер косвенного нагрева']);
        $this->assertSame('/podbor-dymohoda', $variant['notes'][0]['url']);
        $this->assertSame(1500.0, $variant['install_from']);
        $this->assertSame(round($variant['equipment_total'] + 1500, 2), $variant['total_from']);
    }

    public function test_endpoint_builds_the_kit_logs_it_for_cart_and_callback_and_validates_input(): void
    {
        $boiler = $this->item('nastennye-gazovye', 'Газовый котёл BAXI ECO Nova 24F настенный', 1890, 'BAXI');
        $this->selectorReturns($boiler);

        $response = $this->postJson(route('boiler-room-kit.build'), [
            'area' => 120, 'floors' => 1, 'fuel' => 'gas', 'hot_water' => 'combi', 'heating' => 'radiators', 'has_chimney' => false,
        ])->assertOk();

        $run = PublicAiSelectionRun::query()->findOrFail($response->json('run_id'));
        $this->assertStringStartsWith('Котельная под ключ: дом 120 м²', $run->intent);
        $this->assertContains($boiler->id, $run->result_product_ids);
        $this->assertStringContainsString('BAXI ECO Nova', $run->answers['kit']);

        $this->postJson(route('ai-selection.event'), [
            'run_id' => $run->id, 'run_token' => $response->json('run_token'), 'event' => 'cart_added', 'product_id' => $boiler->id,
        ])->assertOk();
        $this->assertSame('cart_added', $run->fresh()->status);

        $this->postJson(route('boiler-room-kit.build'), ['fuel' => 'gas'])->assertStatus(422)->assertJsonValidationErrors('area');
    }

    public function test_page_and_helper_menu_offer_the_boiler_room(): void
    {
        $this->get(route('boiler-room-kit'))->assertOk()
            ->assertSee('Котельная под ключ')
            ->assertSee('Собрать котельную')
            ->assertSee(route('boiler-room-kit.build'), false);

        $this->assertStringContainsString(route('boiler-room-kit'), view('partials.ai-product-selector')->render());
    }

    /** @param array<string, mixed> $overrides */
    private function input(array $overrides): array
    {
        return array_replace(['area' => 150, 'floors' => 1, 'fuel' => 'gas', 'hot_water' => 'combi', 'heating' => 'radiators', 'has_chimney' => false], $overrides);
    }

    private function selectorReturns(Product $boiler): void
    {
        $this->mock(PublicAiProductSelection::class)->shouldReceive('recommend')->andReturn(['products' => [$this->payload($boiler, 'optimal')]]);
    }

    /** @return array<string, mixed> */
    private function payload(Product $boiler, string $role): array
    {
        return [
            'id' => $boiler->id, 'name' => $boiler->name, 'price' => (float) $boiler->price,
            'price_formatted' => number_format((float) $boiler->price, 2, '.', ' ').' BYN', 'availability' => 'В наличии',
            'image' => null, 'url' => '/x/'.$boiler->slug, 'can_add_to_cart' => true, 'role' => $role, 'reason' => 'Подходит по мощности',
        ];
    }

    private function catalog(): void
    {
        $this->item('membrannye-baki', 'Расширительный бак VT24 верт. белый', 70);
        $this->item('membrannye-baki', 'Расширительный бак VT50 верт. белый', 120);
        $this->item('membrannye-baki', 'Расширительный бак VT80 верт. белый', 160);
        $this->item('membrannye-baki', 'Гидроаккумулятор VT50 верт. синий.', 90);
        $this->item('membrannye-baki', 'Расширительный бак ПБ 8 (8 л, плоский)', 40);
        $this->item('tsirkulyatsionnyie', 'Насос Unipump UPC 25-40 180', 150);
        $this->item('tsirkulyatsionnyie', 'Насос Unipump UPC 25-60 180', 190);
        $this->item('gruppy-bystrogo-montazha-kotelnyx', 'Группа безопасности котла Varmega VM16301, 1", сталь, до 50 кВт', 60);
        $this->item('gruppy-bystrogo-montazha-kotelnyx', 'Группа безопасности котла Varmega VM16302, 1", сталь, до 100 кВт', 80);
        $this->item('gruppy-bystrogo-montazha-kotelnyx', 'Насосная группа с термостатическим смесительным вентилем SMTC1 125 - DN 25 с насосом Wilo', 700);
        $this->item('gidravlicheskie-razdeliteli-i-kollektory', 'Гидравлический разделитель с коллектором KOTLOV GE ГРК-70/3', 400);
        $this->item('kosvennye', 'Бойлер косвенного нагрева Royal Thermo AQUATEC INOX RTWX 100 напольный', 1100);
        $this->item('kosvennye', 'Бойлер косвенного нагрева TERMICA AMET 150 INOX', 1300);
        $this->item('predokhranitelnaya-i-reguliruyushchaya-armatura', 'Группа безопасности бойлера Varmega VM16901, 3/4"', 45);
        $this->item('koaxial-dymoxod', 'Комплект дымохода АНТИЛЕД УНИВЕРСАЛ 60/100 L=750 мм KRATS', 120);
        $this->item('koaxial-dymoxod', 'Коаксиальный дымоход 60/100 BAXI оригинальный комплект', 160);
    }

    private function item(string $categorySlug, string $name, float $price, ?string $brand = null): Product
    {
        $category = Category::query()->firstOrCreate(['slug' => $categorySlug], ['name' => $categorySlug, 'is_active' => true]);
        $product = Product::query()->create([
            'category_id' => $category->id,
            'brand_id' => $brand ? Brand::query()->firstOrCreate(['slug' => Str::slug($brand)], ['name' => $brand, 'is_active' => true])->id : null,
            'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(4), 'sku' => 'KIT-'.Str::random(8),
            'price' => $price, 'currency' => 'BYN', 'is_active' => true, 'is_archived' => false,
            'in_stock' => true, 'availability_status' => Product::AVAILABILITY_IN_STOCK,
        ]);
        SupplierProduct::query()->create([
            'supplier_id' => $this->supplier->id, 'product_id' => $product->id, 'supplier_article' => 'A-'.$product->id,
            'price_byn' => round($price * 0.8, 2), 'in_stock' => true, 'stock_status' => 'in_stock',
        ]);

        return $product;
    }
}
