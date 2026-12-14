<?php

namespace Tests\Feature;

use App\Filament\Pages\YandexDelivery;
use App\Filament\Resources\YandexShipments\Pages\ListYandexShipments;
use App\Filament\Resources\YandexShipments\YandexShipmentResource;
use App\Models\User;
use App\Services\Shipping\YandexDeliveryConnection;
use App\Services\Shipping\YandexDeliverySettings;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class YandexDeliveryConnectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Cache::flush();
        Http::preventStrayRequests();
    }

    public function test_token_is_encrypted_preserved_on_blank_edit_and_never_returned_in_summary(): void
    {
        $settings = app(YandexDeliverySettings::class);
        $settings->save('test-token-private', 'warehouse');
        $this->assertStringNotContainsString('test-token-private', Storage::disk('local')->get('shipping/yandex/connection.enc'));
        $settings->save('', 'office');
        $this->assertSame('test-token-private', $settings->token());
        $this->assertSame(['configured' => true, 'pickup_point' => 'office', 'name' => 'Офис', 'address' => 'Минск, ул. Селицкого, 39Б', 'phone' => '+375293512982'], $settings->summary());
        Http::assertNothingSent();
    }

    public function test_check_sends_only_one_tariff_request_and_has_no_claim_side_effects(): void
    {
        app(YandexDeliverySettings::class)->save('test-token-private', 'warehouse');
        Http::fake(['*' => Http::response(['available_tariffs' => [
            ['name' => 'express', 'title' => 'test-token-private'], ['name' => 'cargo'],
        ]])]);
        $result = app(YandexDeliveryConnection::class)->check();
        $this->assertSame(['Экспресс', 'Грузовой'], $result['tariffs']);
        $this->assertStringNotContainsString('test-token-private', json_encode($result));
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r->method() === 'POST'
            && $r->url() === 'https://b2b.taxi.yandex.net/b2b/cargo/integration/v2/tariffs'
            && $r->hasHeader('Authorization', 'Bearer test-token-private')
            && $r->data() === ['fullname' => 'Минск, ул. Селицкого, 23/10']);
        try {
            app(YandexDeliveryConnection::class)->check();
            $this->fail('Repeated check must be rate limited');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('15 секунд', $e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_bad_token_and_malformed_response_do_not_expose_provider_body(): void
    {
        app(YandexDeliverySettings::class)->save('test-token-private', 'warehouse');
        foreach ([401, 403, 429, 500, 302, 200] as $status) {
            Cache::flush();
            Http::fake(['*' => Http::response(['message' => 'test-token-private'], $status)]);
            try {
                app(YandexDeliveryConnection::class)->check();
                $this->fail('Invalid response must fail safely');
            } catch (\RuntimeException $e) {
                $this->assertStringNotContainsString('test-token-private', $e->getMessage());
            }
        }
    }

    public function test_check_requires_settings_and_accepts_empty_tariff_list_without_calling_a_courier(): void
    {
        try {
            app(YandexDeliveryConnection::class)->check();
            $this->fail('Missing token must fail');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Сначала сохраните', $e->getMessage());
        }
        Http::assertNothingSent();
        app(YandexDeliverySettings::class)->save('test-token-private', 'warehouse');
        Http::fake(['*' => Http::response(['available_tariffs' => []])]);
        $this->assertFalse(app(YandexDeliveryConnection::class)->check()['has_tariffs']);
        Http::assertSentCount(1);
    }

    public function test_admin_saves_secret_and_office_in_the_shipments_screen_without_exposing_token(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        Livewire::test(ListYandexShipments::class)
            ->callAction('connection', data: ['token' => 'modal-test-secret', 'pickup_point' => 'office'])
            ->assertHasNoActionErrors()->assertDontSee('modal-test-secret');
        $this->assertSame('modal-test-secret', app(YandexDeliverySettings::class)->token());
        $this->assertSame('office', app(YandexDeliverySettings::class)->summary()['pickup_point']);
        Livewire::test(ListYandexShipments::class)->mountAction('connection')->assertActionDataSet(['token' => '', 'pickup_point' => 'office']);
        Http::assertNothingSent();
    }

    public function test_calculator_screen_renders_action_modals_and_saves_the_maps_key(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        // The calculator screen has no table, so the page itself must render the action modals.
        $html = $this->get(\App\Filament\Resources\YandexShipments\YandexShipmentResource::getUrl())->assertOk()
            ->assertSeeText('Ключ Яндекс Карт')->getContent();
        // Topbar and sidebar have their own containers; the third one belongs to the page.
        $this->assertGreaterThanOrEqual(3, substr_count($html, 'wire:partial="action-modals"'));
        Livewire::test(ListYandexShipments::class)
            ->callAction('yandexMapsKey', data: ['key' => '0a1b2c3d-4e5f-6789-abcd-ef0123456789'])
            ->assertHasNoActionErrors();
        $this->assertTrue(app(\App\Services\Maps\YandexMapsKey::class)->enabled());
        $this->assertSame('…6789', app(\App\Services\Maps\YandexMapsKey::class)->masked());
    }

    public function test_managers_use_the_same_shipments_menu_but_cannot_manage_connection(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        app(YandexDeliverySettings::class)->save('test-token-private', 'warehouse');
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->actingAs($manager);
        $page = Livewire::test(ListYandexShipments::class)->assertSuccessful()->assertDontSee('test-token-private');
        $page->call('checkConnection')->assertForbidden();
        $this->assertSame('test-token-private', app(YandexDeliverySettings::class)->token());
        Http::assertNothingSent();
    }

    public function test_old_url_redirects_to_the_single_menu_for_managers_and_admins(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->assertFalse(YandexDelivery::shouldRegisterNavigation());
        foreach (['admin', 'manager'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'is_active' => true]));
            $this->get(YandexDelivery::getUrl())->assertRedirect(YandexShipmentResource::getUrl());
        }
        $this->actingAs(User::factory()->create())->get(YandexDelivery::getUrl())->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_check_inside_the_single_screen_uses_selected_office_and_inactive_admin_is_blocked(): void
    {
        Storage::disk('local')->put('shipping/yandex/connection.enc', Crypt::encryptString(json_encode(['token' => 'legacy-private-token', 'address' => 'Минск, ул. Селицкого, 39Б'])));
        $this->assertSame('warehouse', app(YandexDeliverySettings::class)->summary()['pickup_point']);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin);
        $page = Livewire::test(ListYandexShipments::class)
            ->callAction('connection', data: ['token' => '', 'pickup_point' => 'office'])->assertHasNoActionErrors();
        Http::fake(['*' => Http::response(['available_tariffs' => [['name' => 'cargo']]])]);
        $page->callAction('checkConnection')->assertSet('checkResult.tariffs', ['Грузовой'])->assertDontSee('legacy-private-token');
        Http::assertSent(fn ($r) => $r->url() === 'https://b2b.taxi.yandex.net/b2b/cargo/integration/v2/tariffs' && $r->data() === ['fullname' => 'Минск, ул. Селицкого, 39Б']);
        $this->assertSame('legacy-private-token', app(YandexDeliverySettings::class)->token());
        $admin->update(['is_active' => false]);
        $page->call('checkConnection')->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_invalid_pickup_cannot_overwrite_saved_settings_from_the_modal(): void
    {
        app(YandexDeliverySettings::class)->save('test-token-private', 'warehouse');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        Livewire::test(ListYandexShipments::class)->callAction('connection', data: ['token' => '', 'pickup_point' => 'unknown'])->assertHasActionErrors(['pickup_point']);
        $this->assertSame('warehouse', app(YandexDeliverySettings::class)->summary()['pickup_point']);
        $this->assertSame('test-token-private', app(YandexDeliverySettings::class)->token());
        Http::assertNothingSent();
    }
}
