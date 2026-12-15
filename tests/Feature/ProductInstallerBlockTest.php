<?php

namespace Tests\Feature;

use App\Mail\InstallerLeadMail;
use App\Models\B2bClient;
use App\Models\Category;
use App\Models\City;
use App\Models\InstallerPlacement;
use App\Models\InstallerProfile;
use App\Models\InstallRequest;
use App\Models\InstallRequestLead;
use App\Models\PartnerBranch;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierProduct;
use App\Models\User;
use App\Services\InstallerLeads\InstallerLeadDispatcher;
use App\Services\Installers\ProductInstallerPlacements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductInstallerBlockTest extends TestCase
{
    use RefreshDatabase;

    private City $minsk;

    private City $brest;

    private Category $gas;

    private Category $wallGas;

    private Category $electric;

    private Product $boiler;

    private InstallerProfile $misters;

    private InstallerPlacement $placement;

    protected function setUp(): void
    {
        parent::setUp();
        config(['installer_leads.enabled' => true, 'services.turnstile.enabled' => false]);
        $this->minsk = $this->city('minsk', 'Минск', 'в Минске');
        $this->brest = $this->city('brest', 'Брест', 'в Бресте');
        $this->gas = Category::query()->create(['parent_id' => 0, 'name' => 'Газовые котлы', 'slug' => 'gazovye', 'is_active' => true]);
        $this->wallGas = Category::query()->create(['parent_id' => $this->gas->id, 'name' => 'Настенные газовые котлы', 'slug' => 'nastennye-gazovye-test', 'is_active' => true]);
        $this->electric = Category::query()->create(['parent_id' => 0, 'name' => 'Электрические котлы', 'slug' => 'elektricheskie', 'is_active' => true]);
        $this->boiler = $this->product($this->wallGas, 'gas-boiler-test', 'Газовый котёл Тест 24', 'GAS-24');
        $this->misters = $this->installer('up-misters-test', 'УП «МИСТЕРС»', 'misters@example.test');
        $this->placement = InstallerPlacement::query()->create([
            'installer_profile_id' => $this->misters->id, 'city_id' => $this->minsk->id, 'category_id' => $this->gas->id, 'is_active' => true,
        ]);
    }

    public function test_gas_boiler_subcategory_in_chosen_minsk_shows_the_block_and_the_installer(): void
    {
        $response = $this->chosenCity('minsk')->get($this->url($this->boiler))->assertOk();

        $response->assertSee('Монтаж под ключ в Минске')
            ->assertDontSee('Выбрать монтажника')
            ->assertSee('УП «МИСТЕРС»')
            ->assertDontSee('tel:+375440000000', false)
            ->assertSee('installer-placements/'.$this->placement->id.'/profile', false)
            ->assertSee('Связаться')
            ->assertSee('Монтажник перезвонит и уточнит стоимость и состав работ')
            ->assertDontSee('Реклама</span>', false)
            ->assertDontSee('подключение газа')
            ->assertDontSee('первый пуск');
        // The purchase stays as it was and comes before the block (on the phone: before the specifications tab).
        $html = $response->getContent();
        $this->assertStringContainsString('btn-add-to-cart', $html);
        $this->assertLessThan(strpos($html, 'data-product-installer-block'), strpos($html, 'btn-add-to-cart'));
        $this->assertLessThan(strpos($html, 'section-product-description'), strpos($html, 'data-product-installer-block'));
    }

    public function test_city_detected_automatically_counts_as_well(): void
    {
        // Detected by IP (the cookie the site sets with source «auto») and the default Minsk show the block.
        $this->withUnencryptedCookie('selected_city', 'minsk')->withUnencryptedCookie('selected_city_source', 'auto')
            ->get($this->url($this->boiler))->assertOk()->assertSee('data-product-installer-block', false);
        $this->get($this->url($this->boiler))->assertOk()->assertSee('data-product-installer-block', false);
    }

    public function test_no_block_in_another_city_chosen_or_detected(): void
    {
        $this->chosenCity('brest')->get($this->url($this->boiler))->assertOk()->assertDontSee('data-product-installer-block', false);
        $this->withUnencryptedCookie('selected_city', 'brest')->withUnencryptedCookie('selected_city_source', 'auto')
            ->get($this->url($this->boiler))->assertOk()->assertDontSee('data-product-installer-block', false);
    }

    public function test_no_block_for_an_electric_boiler_in_minsk_even_with_gas_in_its_name(): void
    {
        $electric = $this->product($this->electric, 'electric-boiler-test', 'Электрокотёл (замена газового котла) 9 кВт', 'EL-9');

        $this->chosenCity('minsk')->get($this->url($electric))->assertOk()->assertDontSee('data-product-installer-block', false);
    }

    public function test_inactive_or_expired_placement_is_not_shown(): void
    {
        $this->placement->update(['ends_at' => now()->subDay()]);
        $this->chosenCity('minsk')->get($this->url($this->boiler))->assertOk()->assertDontSee('data-product-installer-block', false);

        $this->placement->update(['ends_at' => null, 'is_active' => false]);
        $this->chosenCity('minsk')->get($this->url($this->boiler))->assertOk()->assertDontSee('data-product-installer-block', false);
    }

    public function test_paid_place_is_marked_reklama(): void
    {
        $this->placement->update(['is_advertisement' => true]);

        $this->chosenCity('minsk')->get($this->url($this->boiler))->assertOk()->assertSee('Реклама</span>', false);
    }

    public function test_profile_link_opens_the_profile_and_counts_the_click(): void
    {
        $this->get(route('installer-placements.profile', ['placement' => $this->placement->id, 'product' => $this->boiler->id]))
            ->assertRedirect(route('installers.show', $this->misters->slug));
        $this->get(route('installers.show', $this->misters->slug))->assertOk()->assertSee('УП «МИСТЕРС»');

        $this->assertDatabaseHas('installer_placement_events', [
            'installer_placement_id' => $this->placement->id, 'event' => 'profile', 'product_id' => $this->boiler->id,
        ]);
    }

    public function test_profile_shows_only_published_work_and_does_not_invent_verification(): void
    {
        Mail::fake();
        $this->misters->update(['is_verified' => false]);
        $this->misters->works()->create([
            'title' => 'Демонстрационная котельная', 'is_published' => true,
            'photos' => ['img/installers/misters/vaillant-four-circuits/01-vaillant-boiler-room.jpg'],
        ]);
        $this->misters->works()->create(['title' => 'Неопубликованный объект', 'is_published' => false]);

        $this->get(route('installers.show', $this->misters->slug))->assertOk()
            ->assertSee('Демонстрационная котельная')->assertDontSee('Неопубликованный объект')
            ->assertSee('Монтажник на KOTLOV')->assertDontSee('Проверенный специалист KOTLOV')
            ->assertSeeInOrder(['Портфолио работ', 'Как начинается работа со специалистом']);
        $this->assertSame(0, InstallRequest::count());
        Mail::assertNothingSent();
    }

    public function test_unpublished_profile_has_no_link_and_cannot_be_opened(): void
    {
        $this->misters->update(['is_published' => false]);
        $this->chosenCity('minsk')->get($this->url($this->boiler))->assertOk()
            ->assertDontSee('installer-placements/'.$this->placement->id.'/profile', false);
        $this->get(route('installer-placements.profile', $this->placement))->assertNotFound();
        $this->get(route('installers.show', $this->misters->slug))->assertNotFound();
    }

    public function test_seeing_the_block_counts_an_impression(): void
    {
        $this->postJson(route('installer-placements.impressions'), ['placements' => [$this->placement->id], 'product_id' => $this->boiler->id])
            ->assertOk();

        $this->assertDatabaseHas('installer_placement_events', [
            'installer_placement_id' => $this->placement->id, 'event' => 'impression', 'product_id' => $this->boiler->id,
        ]);
    }

    public function test_request_reaches_only_the_chosen_installer_and_lands_in_crm(): void
    {
        Mail::fake();
        // Another active installer who takes every request from the general queue must not get this one.
        $other = $this->installer('other-installer', 'Другой монтаж', 'other@example.test');

        $this->chosenCity('minsk')->from($this->url($this->boiler))
            ->post(route('install-requests.store'), $this->form())
            ->assertRedirect($this->url($this->boiler))
            ->assertSessionHas('success');

        $this->assertSame(1, InstallRequest::query()->count());
        $request = InstallRequest::query()->first();
        $this->assertSame('product_page', $request->source);
        $this->assertSame($this->boiler->id, $request->product_id);
        $this->assertSame('Минск', $request->city);
        $this->assertSame($this->misters->id, $request->installer_profile_id);
        $this->assertSame($this->placement->id, $request->installer_placement_id);
        $this->assertSame('GAS-24', $request->project_details['product_sku']);
        $this->assertSame('УП «МИСТЕРС»', $request->project_details['installer_name']);
        $this->assertNotNull($request->leads_sent_at);

        // Delivered to the chosen installer only: one lead, one e-mail to its address.
        $this->assertSame([$this->misters->id], InstallRequestLead::query()->pluck('installer_profile_id')->all());
        Mail::assertSent(InstallerLeadMail::class, 1);
        Mail::assertSent(InstallerLeadMail::class, fn (InstallerLeadMail $mail) => $mail->hasTo('misters@example.test'));
        Mail::assertNotSent(InstallerLeadMail::class, fn (InstallerLeadMail $mail) => $mail->hasTo($other->email));
        // And never offered to the general queue.
        $this->assertFalse(app(InstallerLeadDispatcher::class)->pending()->contains('id', $request->id));

        $this->assertDatabaseHas('installer_placement_events', [
            'installer_placement_id' => $this->placement->id, 'event' => 'request', 'install_request_id' => $request->id,
        ]);
    }

    public function test_admin_sees_that_the_request_went_to_the_installer(): void
    {
        Mail::fake();
        $this->chosenCity('minsk')->from($this->url($this->boiler))->post(route('install-requests.store'), $this->form());
        $request = InstallRequest::query()->firstOrFail();
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $this->actingAs($admin)->get('/admin/install-requests')->assertOk()
            ->assertSee('Передана монтажнику')->assertSee('Отправлена')->assertSee('Карточка товара');
        $this->actingAs($admin)->get('/admin/install-requests/'.$request->id)->assertOk()
            ->assertSee('GAS-24')->assertSee('Отправлено: 1');
        $this->actingAs($admin)->get('/admin/installer-placements')->assertOk()
            ->assertSee('Заявки на звонок')->assertSee('Показы блока');
    }

    public function test_one_submission_makes_one_request(): void
    {
        Mail::fake();
        $form = $this->form();

        $this->chosenCity('minsk')->from($this->url($this->boiler))->post(route('install-requests.store'), $form)->assertSessionHas('success');
        $this->chosenCity('minsk')->from($this->url($this->boiler))->post(route('install-requests.store'), $form)->assertSessionHas('success');

        $this->assertSame(1, InstallRequest::query()->count());
        Mail::assertSent(InstallerLeadMail::class, 1);
    }

    public function test_installer_switched_off_before_submission_makes_no_request_and_asks_to_choose_again(): void
    {
        Mail::fake();
        $this->placement->update(['is_active' => false]);

        $this->chosenCity('minsk')->from($this->url($this->boiler))
            ->post(route('install-requests.store'), $this->form())
            ->assertRedirect($this->url($this->boiler))
            ->assertSessionHasErrors('installer_placement_id')
            ->assertSessionHas('installer_choice_reopen', true);

        $this->assertSame(0, InstallRequest::query()->count());
        $this->assertSame(0, InstallRequestLead::query()->count());
        Mail::assertNothingSent();
    }

    public function test_installer_not_offered_for_this_product_or_city_is_rejected(): void
    {
        Mail::fake();
        $electric = $this->product($this->electric, 'electric-boiler-2', 'Электрокотёл 12 кВт', 'EL-12');

        $this->chosenCity('minsk')->from($this->url($electric))
            ->post(route('install-requests.store'), ['product_id' => $electric->id] + $this->form())
            ->assertSessionHasErrors('installer_placement_id');
        $this->chosenCity('brest')->from($this->url($this->boiler))
            ->post(route('install-requests.store'), $this->form())
            ->assertSessionHasErrors('installer_placement_id');
        $this->misters->update(['status' => 'paused']);
        $this->chosenCity('minsk')->from($this->url($this->boiler))
            ->post(route('install-requests.store'), $this->form())
            ->assertSessionHasErrors('installer_placement_id');

        $this->assertSame(0, InstallRequest::query()->count());
        Mail::assertNothingSent();
    }

    public function test_misters_expansion_covers_equipment_in_other_cities_but_not_lida_or_unrelated_products(): void
    {
        Mail::fake();
        $categories = $this->expandMisters();
        foreach (['kotly', 'pechki', 'topki', 'elektrokamini', 'pechi-dlya-bani', 'radiatory', 'teplyj-pol', 'teplovyie-nasosyi', 'dymohody', 'pelletnye-gorelki'] as $slug) {
            $product = $this->product($categories[$slug], 'equipment-'.$slug, 'Тестовое оборудование', 'TEST-'.$slug);
            $this->assertCount(1, app(ProductInstallerPlacements::class)->forProduct($product, $this->brest));
        }
        $this->chosenCity('brest')->get($this->url($this->boiler))->assertOk()
            ->assertSee('Монтаж под ключ в Бресте')->assertSee('УП «МИСТЕРС»')->assertSee('Выезд по Беларуси');
        $electric = $this->product($this->electric->fresh(), 'electric-national', 'Электрокотёл', 'E-NAT');
        $this->assertCount(1, app(ProductInstallerPlacements::class)->forProduct($electric, $this->brest));
        $lida = City::where('slug', 'lida')->firstOrFail();
        $this->assertCount(0, app(ProductInstallerPlacements::class)->forProduct($this->boiler, $lida));
        $this->chosenCity('minsk')->get(str_replace('kotlov.by', 'lida.kotlov.by', $this->url($this->boiler)))
            ->assertOk()->assertDontSee('data-product-installer-block', false);
        $unrelated = Category::create(['parent_id' => 0, 'slug' => 'garden-tools-test', 'name' => 'Инструмент', 'is_active' => true]);
        $tool = $this->product($unrelated, 'garden-tool', 'Инструмент', 'TOOL');
        $this->assertCount(0, app(ProductInstallerPlacements::class)->forProduct($tool, $this->brest));
        $this->assertTrue($this->misters->fresh()->nationwide);
        $this->assertContains('fireplace', $this->misters->fresh()->specializations);
        $this->assertTrue($this->placement->fresh()->is_active);
        $this->assertCount(1, app(ProductInstallerPlacements::class)->forProduct($this->boiler, $this->minsk));
        $count = InstallerPlacement::count();
        (require database_path('migrations/2026_12_15_120000_expand_misters_product_placements.php'))->up();
        $this->assertSame($count, InstallerPlacement::count());
        Mail::assertNothingSent();
    }

    public function test_expanded_fireplace_request_keeps_its_city_kind_and_chosen_installer(): void
    {
        Mail::fake();
        $categories = $this->expandMisters();
        $product = $this->product($categories['topki'], 'fireplace-national', 'Каминная топка', 'FP-NAT');
        $placement = app(ProductInstallerPlacements::class)->forProduct($product, $this->brest)->sole();
        $form = array_replace($this->form(), ['product_id' => $product->id, 'installer_placement_id' => $placement->id]);
        $this->chosenCity('brest')->from($this->url($product))->post(route('install-requests.store'), $form)->assertSessionHas('success');
        $request = InstallRequest::sole();
        $this->assertSame('fireplace', $request->specialization);
        $this->assertSame('Брест', $request->city);
        $this->assertSame($this->misters->id, $request->installer_profile_id);
        Mail::assertSent(InstallerLeadMail::class, 1);
        $this->chosenCity('minsk')->from(str_replace('kotlov.by', 'lida.kotlov.by', $this->url($product)))
            ->post('https://lida.kotlov.by/install-request', array_replace($form, ['submission_id' => (string) Str::uuid()]))
            ->assertSessionHasErrors('installer_placement_id');
        $this->assertSame(1, InstallRequest::count());
        Mail::assertSent(InstallerLeadMail::class, 1);
    }

    public function test_requests_from_regional_and_small_cities_keep_context_in_mail_and_crm(): void
    {
        Mail::fake();
        $cases = [
            ['minsk', 'Минск', 'kotly', 'heating'], ['brest', 'Брест', 'topki', 'fireplace'],
            ['gomel', 'Гомель', 'radiatory', 'radiators'], ['grodno', 'Гродно', 'teplyj-pol', 'underfloor'],
            ['vitebsk', 'Витебск', 'teplovyie-nasosyi', 'heatpump'], ['mogilev', 'Могилёв', 'pechki', 'fireplace'],
            ['borisov', 'Борисов', 'tverdotoplivnye', 'solid_fuel'], ['malorita', 'Малорита', 'kotly-na-pelletah', 'pellet'],
            ['oshmyanyi', 'Ошмяны', 'pechi-dlya-bani', 'sauna'],
        ];
        foreach (array_slice($cases, 2) as [$slug, $name]) {
            $this->city($slug, $name, 'в '.$name);
        }
        $categories = $this->expandMisters();
        foreach (['tverdotoplivnye', 'kotly-na-pelletah'] as $slug) {
            $categories[$slug] = Category::firstOrCreate(['slug' => $slug], ['name' => $slug, 'parent_id' => $categories['kotly']->id, 'is_active' => true]);
            $categories[$slug]->update(['parent_id' => $categories['kotly']->id, 'is_active' => true]);
        }
        foreach ($cases as $index => [$slug, $name, $category, $kind]) {
            $city = City::where('slug', $slug)->firstOrFail();
            $product = $this->product($categories[$category], 'context-'.$slug, 'Тестовое оборудование '.$name, 'CONTEXT-'.$slug);
            $placement = app(ProductInstallerPlacements::class)->forProduct($product, $city)->sole();
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.($index + 1)])->chosenCity($slug)
                ->from($this->url($product))->post(route('install-requests.store'), array_replace($this->form(), [
                    'product_id' => $product->id, 'installer_placement_id' => $placement->id,
                ]))->assertSessionHas('success');
            $request = InstallRequest::latest('id')->firstOrFail();
            $this->assertSame($name, $request->city);
            $this->assertSame($kind, $request->specialization);
            $this->assertSame($product->id, $request->product_id);
            $this->assertSame($this->misters->id, $request->installer_profile_id);
            $this->assertNotNull($request->leads()->sole()->notified_at);
            $mail = Mail::sent(InstallerLeadMail::class)->last();
            $this->assertTrue($mail->hasTo('misters@example.test'));
            $html = $mail->render();
            foreach ([$name, $product->name, $product->sku, InstallRequest::SPECIALIZATIONS[$kind]] as $text) {
                $this->assertStringContainsString($text, $html);
            }
            $this->get($mail->leadUrl)->assertOk()->assertSee($product->name)->assertSee($product->sku)->assertSee($name);
        }
        $this->assertSame(count($cases), InstallRequest::count());
        $this->assertSame(count($cases), InstallRequestLead::count());
        Mail::assertSent(InstallerLeadMail::class, count($cases));
        $oldName = $product->name;
        $product->update(['name' => 'Переименованный товар']);
        $this->assertSame($oldName, $request->fresh()->installationProductName());
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin)->get('/admin/install-requests')->assertOk()
            ->assertSee('CONTEXT-brest')->assertSee('Монтаж твердотопливного котла')->assertSee('Монтаж пеллетного котла');
        $this->get('/admin/install-requests/'.$request->id)->assertOk()
            ->assertSee($oldName)->assertSee('CONTEXT-oshmyanyi')->assertSee('Ошмяны')->assertSee('Монтаж банной печи');
    }

    private function expandMisters(): array
    {
        $this->misters->update(['slug' => 'up-misters']);
        $lida = $this->city('lida', 'Лида', 'в Лиде');
        $lida->update(['storefront_enabled' => true]);
        $client = B2bClient::create(['user_id' => User::factory()->create()->id,
            'status' => 'approved', 'partner_type' => 'wholesale', 'company_name' => 'Тестовый партнёр Лида']);
        PartnerBranch::create(['city_id' => $lida->id, 'b2b_client_id' => $client->id,
            'name' => 'Тестовый магазин Лида', 'address' => 'Тестовый адрес', 'phones' => ['+375290000000'],
            'working_hours' => 'Пн–Пт 9:00–18:00', 'is_active' => true]);
        $categories = [];
        foreach (['kotly', 'pechki', 'topki', 'elektrokamini', 'pechi-dlya-bani', 'radiatory', 'teplyj-pol', 'teplovyie-nasosyi', 'dymohody', 'pelletnye-gorelki'] as $slug) {
            $categories[$slug] = Category::firstOrCreate(['slug' => $slug], ['parent_id' => 0, 'name' => $slug, 'is_active' => true]);
        }
        $this->gas->update(['parent_id' => $categories['kotly']->id]);
        $this->electric->update(['parent_id' => $categories['kotly']->id]);
        (require database_path('migrations/2026_12_15_120000_expand_misters_product_placements.php'))->up();

        return $categories;
    }

    /** @return array<string, mixed> */
    private function form(): array
    {
        return [
            'source' => 'product_page',
            'product_id' => $this->boiler->id,
            'installer_placement_id' => $this->placement->id,
            'submission_id' => (string) Str::uuid(),
            'customer_name' => 'Тестовый клиент',
            'customer_phone' => '+375291112233',
            'description' => 'Частный дом',
        ];
    }

    private function chosenCity(string $slug): static
    {
        return $this->withUnencryptedCookie('selected_city', $slug)->withUnencryptedCookie('selected_city_source', 'manual');
    }

    private function url(Product $product): string
    {
        return 'https://kotlov.by/'.$product->category->slug.'/'.$product->slug;
    }

    private function city(string $slug, string $name, string $in): City
    {
        return City::query()->create(['slug' => $slug, 'name' => $name, 'name_in' => $in, 'name_title' => $name,
            'region' => $slug === 'minsk' ? 'Минск' : null, 'is_active' => true, 'storefront_enabled' => false]);
    }

    private function product(Category $category, string $slug, string $name, string $sku): Product
    {
        $product = Product::query()->create(['category_id' => $category->id, 'name' => $name, 'slug' => $slug, 'sku' => $sku,
            'price' => 2000, 'is_active' => true, 'is_archived' => false, 'in_stock' => true, 'availability_status' => Product::AVAILABILITY_IN_STOCK]);
        $supplier = Supplier::query()->firstOrCreate(['code' => 'installer-test-supplier'], ['name' => 'Поставщик', 'is_active' => true]);
        SupplierProduct::query()->create(['supplier_id' => $supplier->id, 'product_id' => $product->id, 'supplier_article' => $sku,
            'in_stock' => true, 'stock_quantity' => 3, 'price_byn' => 1500, 'match_status' => 'matched', 'last_stock_synced_at' => now()]);

        return $product->load('category');
    }

    private function installer(string $slug, string $company, string $email): InstallerProfile
    {
        return InstallerProfile::query()->create([
            'user_id' => User::factory()->create(['role' => 'installer'])->id,
            'contact_name' => 'Леонид', 'company_name' => $company, 'email' => $email, 'phone' => '+375440000000',
            'city' => 'Минск', 'region' => 'Минск', 'work_regions' => ['Минск'], 'work_cities' => ['Минск'],
            'specializations' => ['heating'], 'short_description' => 'Монтаж котельных и инженерных систем.',
            'slug' => $slug, 'status' => 'active', 'is_published' => true, 'lead_notifications' => true,
        ]);
    }
}
