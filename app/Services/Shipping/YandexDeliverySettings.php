<?php

namespace App\Services\Shipping;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class YandexDeliverySettings
{
    private const PATH = 'shipping/yandex/connection.enc';

    public function summary(): array
    {
        $data = $this->read();

        return ['configured' => filled($data['token'] ?? null), 'address' => $data['address'] ?? ''];
    }

    public function token(): string
    {
        return (string) ($this->read()['token'] ?? '');
    }

    public function save(?string $token, string $address): void
    {
        Cache::lock('yandex-delivery-settings', 10)->block(3, function () use ($token, $address): void {
            $old = $this->read();
            $data = ['token' => trim((string) $token) ?: ($old['token'] ?? ''), 'address' => trim($address)];
            Validator::make($data, [
                'token' => ['required', 'string', 'max:4096', 'regex:/^[A-Za-z0-9._~+\/-]+={0,2}$/D'],
                'address' => ['required', 'string', 'max:500'],
            ], ['token.required' => 'Введите API-токен Яндекс Доставки.', 'token.regex' => 'Введите только токен, без Authorization: Bearer и пробелов.'])->validate();
            $disk = Storage::disk('local');
            if (! $disk->put(self::PATH, Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR)))) {
                throw new \RuntimeException('Не удалось сохранить настройки Яндекс Доставки.');
            }
            @chmod($disk->path(self::PATH), 0600);
        });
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
