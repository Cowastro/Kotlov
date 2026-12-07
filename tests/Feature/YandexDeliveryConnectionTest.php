<?php

namespace Tests\Feature;

use App\Filament\Pages\YandexDelivery;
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

    public function test_admin_saves_secret_in_modal_without_exposing_it_afterwards(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        Livewire::test(YandexDelivery::class)
            ->callAction('connection', data: ['token' => 'modal-test-secret'])
            ->assertHasNoActionErrors()
            ->assertSet('connection.pickup_point', 'warehouse')
            ->assertSet('connection.address', 'Минск, ул. Селицкого, 23/10')
            ->assertSet('connection.phone', '+375445041140')
            ->assertDontSee('modal-test-secret');
        $this->assertSame('modal-test-secret', app(YandexDeliverySettings::class)->token());
        Http::assertNothingSent();
    }

    public function test_only_active_admin_can_view_settings_or_run_check_and_saved_token_is_not_hydrated(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $manager = User::factory()->create(['role' => 'manager', 'is_active' => true]);
        $this->actingAs($manager)->get(YandexDelivery::getUrl())->assertForbidden();
        app(YandexDeliverySettings::class)->save('test-token-private', 'warehouse');
        $this->actingAs($admin);
        $page = Livewire::test(YandexDelivery::class)->assertSuccessful()
            ->assertSet('connection.pickup_point', 'warehouse')
            ->assertSet('connection.address', 'Минск, ул. Селицкого, 23/10')
            ->assertSet('connection.phone', '+375445041140');
        $page->assertDontSee('test-token-private');
        $page->mountAction('connection')->assertActionDataSet(['token' => '']);
        $admin->update(['is_active' => false]);
        $page->call('checkConnection')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_legacy_token_defaults_to_warehouse_and_live_selection_persists_without_network_requests(): void
    {
        Storage::disk('local')->put('shipping/yandex/connection.enc', Crypt::encryptString(json_encode([
            'token' => 'legacy-private-token', 'address' => 'Минск, ул. Селицкого, 39Б',
        ])));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        $page = Livewire::test(YandexDelivery::class)
            ->assertSet('pickupPoint', 'warehouse')
            ->assertSet('connection.address', 'Минск, ул. Селицкого, 23/10')
            ->assertSet('connection.phone', '+375445041140')
            ->assertSee('Откуда забрать товар')
            ->set('pickupPoint', 'office')
            ->assertSet('connection.address', 'Минск, ул. Селицкого, 39Б')
            ->assertSet('connection.phone', '+375293512982');
        Http::assertNothingSent();
        $this->assertSame('legacy-private-token', app(YandexDeliverySettings::class)->token());
        Livewire::test(YandexDelivery::class)->assertSet('pickupPoint', 'office');
        Http::fake(['*' => Http::response(['available_tariffs' => [['name' => 'cargo']]])]);
        $page->call('checkConnection')->assertSet('checkResult.tariffs', ['Грузовой']);
        Http::assertSent(fn ($r) => $r->url() === 'https://b2b.taxi.yandex.net/b2b/cargo/integration/v2/tariffs'
            && $r->data() === ['fullname' => 'Минск, ул. Селицкого, 39Б']);
        $page->set('pickupPoint', 'warehouse')->assertSet('checkResult', null)
            ->assertSet('connection.address', 'Минск, ул. Селицкого, 23/10')
            ->assertSet('connection.phone', '+375445041140');
        Http::assertSentCount(1);
    }

    public function test_unknown_pickup_point_and_revoked_admin_cannot_overwrite_saved_selection(): void
    {
        app(YandexDeliverySettings::class)->save('test-token-private', 'warehouse');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->actingAs($admin);
        Livewire::test(YandexDelivery::class)->set('pickupPoint', 'unknown')->assertHasErrors(['pickup_point']);
        $this->assertSame('warehouse', app(YandexDeliverySettings::class)->summary()['pickup_point']);
        $page = Livewire::test(YandexDelivery::class);
        $admin->update(['is_active' => false]);
        $page->set('pickupPoint', 'office')->assertForbidden();
        $this->assertSame('warehouse', app(YandexDeliverySettings::class)->summary()['pickup_point']);
        $this->assertSame('test-token-private', app(YandexDeliverySettings::class)->token());
        Http::assertNothingSent();
    }
}
