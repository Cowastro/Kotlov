<?php

namespace App\Services\Maps;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

/**
 * JavaScript API key of Yandex Maps (developer.tech.yandex.ru). It ends up in the page
 * for the browser to load the map, so restrict it to kotlov.by by HTTP Referer in the
 * Yandex cabinet; here it is kept encrypted and shown to admins only masked.
 */
class YandexMapsKey
{
    private const PATH = 'maps/yandex/js-api-key.enc';

    public static function isValid(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9-]{20,64}$/D', trim($key)) === 1;
    }

    public function get(): string
    {
        if (! Storage::disk('local')->exists(self::PATH)) {
            return '';
        }
        try {
            return (string) (json_decode(Crypt::decryptString(Storage::disk('local')->get(self::PATH)), true)['key'] ?? '');
        } catch (\Throwable) {
            return '';
        }
    }

    public function enabled(): bool
    {
        return self::isValid($this->get());
    }

    public function save(string $key): void
    {
        $key = trim($key);
        if (! self::isValid($key)) {
            throw new \InvalidArgumentException('Ключ Яндекс Карт — строка из латинских букв, цифр и дефисов.');
        }
        $payload = json_encode(['key' => $key, 'saved_at' => now()->toIso8601String()], JSON_THROW_ON_ERROR);
        if (! Storage::disk('local')->put(self::PATH, Crypt::encryptString($payload))) {
            throw new \RuntimeException('Не удалось сохранить ключ Яндекс Карт.');
        }
        @chmod(Storage::disk('local')->path(self::PATH), 0600);
    }

    public function forget(): void
    {
        Storage::disk('local')->delete(self::PATH);
    }

    public function masked(): string
    {
        $key = $this->get();

        return $key === '' ? '' : '…'.substr($key, -4);
    }
}
