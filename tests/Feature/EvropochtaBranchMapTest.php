<?php

namespace Tests\Feature;

use App\Services\Maps\YandexMapsKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EvropochtaBranchMapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Cache::flush();
        config([
            'services.evropochta.token' => 'test-token',
            'services.evropochta.checkout_enabled' => true,
            'services.evropochta.checkout_origin' => 70130010,
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://api-kassa.evropochta.by/api/external/stores' => Http::response([
            ['id' => 70130010, 'type' => 1, 'ops_number' => 612, 'ops_name' => 'Отделение №612', 'city' => 'г. Минск',
                'street' => 'Селицкого', 'house' => '87', 'latitude' => 53.86, 'longitude' => 27.65],
            ['id' => 40930010, 'type' => 1, 'ops_number' => 23, 'ops_name' => 'Отделение №23', 'city' => 'г. Лида',
                'street' => 'Красноармейская', 'house' => '63', 'latitude' => '53.8901', 'longitude' => '25.2994',
                'working_hours' => 'Пн-Пт 09:00-20:00', 'is_large_weight_limit' => true,
                'schedules' => [
                    ['iso_day_of_week' => 1, 'is_working' => true, 'work_time' => '09:00-20:00', 'lunch_time' => '14:00-15:00'],
                    ['iso_day_of_week' => 7, 'is_working' => false, 'work_time' => '', 'lunch_time' => ''],
                ]],
        ])]);
    }

    public function test_map_points_carry_coordinates_and_opening_hours_of_regional_branches(): void
    {
        $this->getJson(route('evropochta.branch-map'))->assertOk()
            ->assertJsonCount(1, 'points')
            ->assertJsonPath('points.0.id', '40930010')
            ->assertJsonPath('points.0.lat', 53.8901)
            ->assertJsonPath('points.0.lng', 25.2994)
            ->assertJsonPath('points.0.hours', 'Пн-Пт 09:00-20:00')
            ->assertJsonPath('points.0.schedule.1.work', '09:00-20:00')
            ->assertJsonPath('points.0.schedule.1.lunch', '14:00-15:00')
            ->assertJsonPath('points.0.schedule.7.work', '')
            ->assertJsonPath('points.0.heavy', true);
    }

    public function test_the_map_button_appears_only_with_a_saved_key(): void
    {
        $this->get(route('evropochta.calculator'))->assertOk()->assertDontSee('Выбрать на карте');

        app(YandexMapsKey::class)->save('0a1b2c3d-4e5f-6789-abcd-ef0123456789');

        $this->get(route('evropochta.calculator'))->assertOk()
            ->assertSee('Выбрать на карте')
            ->assertSee('data-map-key="0a1b2c3d-4e5f-6789-abcd-ef0123456789"', false)
            ->assertSee('evropochta-branch-map.js');
        $this->assertFalse(YandexMapsKey::isValid('bad key; drop'));
    }
}
