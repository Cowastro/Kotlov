<?php

namespace App\Services\Shipping;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/** Phase one: this client can only read tariffs, never create or accept a claim. */
class YandexDeliveryConnection
{
    private const TARIFFS_URL = 'https://b2b.taxi.yandex.net/b2b/cargo/integration/v2/tariffs';

    public function check(): array
    {
        $settings = app(YandexDeliverySettings::class);
        $summary = $settings->summary();
        if (! $summary['configured'] || blank($summary['address'])) {
            throw new \RuntimeException('Сначала сохраните токен и адрес забора.');
        }
        if (! RateLimiter::attempt('yandex-delivery-check', 1, fn () => true, 15)) {
            throw new \RuntimeException('Повторная проверка доступна через 15 секунд.');
        }
        try {
            $response = Http::acceptJson()->asJson()->withToken($settings->token())
                ->withHeaders(['Accept-Language' => 'ru'])->connectTimeout(5)->timeout(15)
                ->withOptions(['allow_redirects' => false])
                ->post(self::TARIFFS_URL, ['fullname' => $summary['address']]);
        } catch (ConnectionException) {
            throw new \RuntimeException('Яндекс Доставка не ответила. Попробуйте проверить подключение позже.');
        }
        if (! $response->successful()) {
            throw new \RuntimeException(match ($response->status()) {
                401, 403 => 'Яндекс не разрешил доступ. Проверьте токен и права корпоративного кабинета.',
                400 => 'Яндекс не смог проверить адрес. Укажите город, улицу и номер дома.',
                429 => 'Яндекс ограничил частоту запросов. Повторите проверку позже.',
                default => 'Не удалось получить тарифы Яндекс Доставки. Повторите проверку позже.',
            });
        }
        $tariffs = $response->json('available_tariffs');
        if (! is_array($tariffs)) {
            throw new \RuntimeException('Яндекс вернул неполный ответ. Подключение пока не подтверждено.');
        }
        // Only recognised tariff codes leave the client; remote response text is never shown or logged.
        $labels = ['courier' => 'Курьер', 'express' => 'Экспресс', 'cargo' => 'Грузовой'];
        $names = [];
        foreach ($tariffs as $tariff) {
            $name = is_array($tariff) ? ($tariff['name'] ?? null) : null;
            if (is_string($name) && isset($labels[$name])) {
                $names[$name] = $labels[$name];
            }
        }

        return ['checked_at' => now()->format('d.m.Y H:i:s'), 'tariffs' => array_values($names), 'has_tariffs' => $tariffs !== []];
    }
}
