<?php

namespace App\Services\Shipping;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class YandexDeliverySettings
{
    private const PATH = 'shipping/yandex/connection.enc';

    public const PICKUP_POINTS = [
        'warehouse' => ['name' => 'Склад', 'address' => 'Минск, ул. Селицкого, 23/10', 'phone' => '+375445041140'],
        'office' => ['name' => 'Офис', 'address' => 'Минск, ул. Селицкого, 39Б', 'phone' => '+375293512982'],
    ];

    public function summary(): array
    {
        $data = $this->read();

        $point = isset(self::PICKUP_POINTS[$data['pickup_point'] ?? '']) ? $data['pickup_point'] : 'warehouse';

        return ['configured' => filled($data['token'] ?? null), 'pickup_point' => $point] + self::PICKUP_POINTS[$point];
    }

    public function token(): string
    {
        return (string) ($this->read()['token'] ?? '');
    }

    public function save(?string $token, string $pickupPoint = 'warehouse'): void
    {
        Cache::lock('yandex-delivery-settings', 10)->block(3, function () use ($token, $pickupPoint): void {
            $old = $this->read();
            $data = ['token' => trim((string) $token) ?: ($old['token'] ?? ''), 'pickup_point' => $pickupPoint];
            Validator::make($data, [
                'token' => ['required', 'string', 'max:4096', 'regex:/^[A-Za-z0-9._~+\/-]+={0,2}$/D'],
                'pickup_point' => ['required', Rule::in(array_keys(self::PICKUP_POINTS))],
            ], ['token.required' => 'Введите API-токен Яндекс Доставки.', 'token.regex' => 'Введите только токен, без Authorization: Bearer и пробелов.'])->validate();
            $this->write($data);
        });
    }

    public function selectPickupPoint(string $pickupPoint): void
    {
        Validator::make(['pickup_point' => $pickupPoint], [
            'pickup_point' => ['required', Rule::in(array_keys(self::PICKUP_POINTS))],
        ])->validate();
        Cache::lock('yandex-delivery-settings', 10)->block(3, function () use ($pickupPoint): void {
            $data = $this->read();
            unset($data['address']);
            $this->write(array_replace($data, ['pickup_point' => $pickupPoint]));
        });
    }

    private function write(array $data): void
    {
        $disk = Storage::disk('local');
        if (! $disk->put(self::PATH, Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR)))) {
            throw new \RuntimeException('Не удалось сохранить настройки Яндекс Доставки.');
        }
        @chmod($disk->path(self::PATH), 0600);
    }

    private function read(): array
    {
        $disk = Storage::disk('local');
        if (! $disk->exists(self::PATH)) {
            return [];
        }
        try {
            return json_decode(Crypt::decryptString($disk->get(self::PATH)), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new \RuntimeException('Не удалось прочитать настройки Яндекс Доставки. Обратитесь к администратору.');
        }
    }
}
