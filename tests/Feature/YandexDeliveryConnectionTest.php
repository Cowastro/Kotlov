<?php

namespace Tests\Feature;

use App\Filament\Pages\YandexDelivery;
use App\Models\User;
use App\Services\Shipping\YandexDeliveryConnection;
use App\Services\Shipping\YandexDeliverySettings;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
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
        $settings->save('test-token-private', 'Минск, ул. Селицкого, 39Б');
        $this->assertStringNotContainsString('test-token-private', Storage::disk('local')->get('shipping/yandex/connection.enc'));
        $settings->save('', 'Минск, другой адрес, 1');
        $this->assertSame('test-token-private', $settings->token());
        $this->assertSame(['configured' => true, 'address' => 'Минск, другой адрес, 1'], $settings->summary());
        Http::assertNothingSent();
    }

    public function test_check_sends_only_one_tariff_request_and_has_no_claim_side_effects(): void
    {
        app(YandexDeliverySettings::class)->save('test-token-private', 'Минск, ул. Селицкого, 39Б');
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
            && $r->data() === ['fullname' => 'Минск, ул. Селицкого, 39Б']);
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
        app(YandexDeliverySettings::class)->save('test-token-private', 'Минск, адрес, 1');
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
        app(YandexDeliverySettings::class)->save('test-token-private', 'Минск, адрес, 1');
        Http::fake(['*' => Http::response(['available_tariffs' => []])]);
        $this->assertFalse(app(YandexDeliveryConnection::class)->check()['has_tariffs']);
        Http::assertSentCount(1);
    }

    public function test_admin_saves_secret_in_modal_without_exposing_it_afterwards(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => true]));
        Livewire::test(YandexDelivery::class)
            ->callAction('connection', data: ['token' => 'modal-test-secret', 'address' => 'Минск, адрес, 1'])
            ->assertHasNoActionErrors()
            ->assertSet('connection', ['configured' => true, 'address' => 'Минск, адрес, 1'])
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
        app(YandexDeliverySettings::class)->save('test-token-private', 'Минск, адрес, 1');
        $this->actingAs($admin);
        $page = Livewire::test(YandexDelivery::class)->assertSuccessful()
            ->assertSet('connection', ['configured' => true, 'address' => 'Минск, адрес, 1']);
        $page->assertDontSee('test-token-private');
        $page->mountAction('connection')->assertActionDataSet(['token' => '', 'address' => 'Минск, адрес, 1']);
        $admin->update(['is_active' => false]);
        $page->call('checkConnection')->assertForbidden();
        Http::assertNothingSent();
    }
}
