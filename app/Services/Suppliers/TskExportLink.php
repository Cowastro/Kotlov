<?php

namespace App\Services\Suppliers;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

/**
 * Personal «Выгрузка товаров» link from the ТСК Насосы cabinet (tsk-nasosy.by).
 * The link is a credential: stored encrypted, never printed, shown only masked.
 */
class TskExportLink
{
    private const PATH = 'suppliers/tsk-nasosy/export-link.enc';

    private const URL_PATTERN = '~^https://tsk-nasosy\.by/vygruzka/[A-Za-z0-9_-]{20,}\.json$~';

    public static function isValidUrl(string $url): bool
    {
        return preg_match(self::URL_PATTERN, trim($url)) === 1;
    }

    /** @return array{url: string, enabled: bool, purchase_from_export: bool, saved_at: ?string} */
    public function get(): array
    {
        if (! Storage::disk('local')->exists(self::PATH)) {
            return ['url' => '', 'enabled' => false, 'purchase_from_export' => false, 'saved_at' => null];
        }
        $data = json_decode(Crypt::decryptString(Storage::disk('local')->get(self::PATH)), true, flags: JSON_THROW_ON_ERROR);

        return ['url' => (string) ($data['url'] ?? ''), 'enabled' => (bool) ($data['enabled'] ?? false),
            'purchase_from_export' => (bool) ($data['purchase_from_export'] ?? false), 'saved_at' => $data['saved_at'] ?? null];
    }

    public function url(): string
    {
        return $this->get()['url'];
    }

    /** The scheduled sync reads the export instead of the old Google Sheet. */
    public function enabled(): bool
    {
        $data = $this->get();

        return $data['enabled'] && self::isValidUrl($data['url']);
    }

    /**
     * «Ваша цена» in the export is the price category ТСК assigned to us. Until
     * they set the right one (Опт 1), linked rows keep the purchase price they have.
     */
    public function purchaseFromExport(): bool
    {
        return $this->get()['purchase_from_export'];
    }

    /** Empty $url keeps the stored link (the form never shows it). */
    public function save(?string $url, bool $enabled, bool $purchaseFromExport = false): void
    {
        $url = filled($url) ? trim((string) $url) : $this->url();
        if (! self::isValidUrl($url)) {
            throw new \InvalidArgumentException('Ссылка должна вести на https://tsk-nasosy.by/vygruzka/….json');
        }
        $payload = json_encode(['url' => $url, 'enabled' => $enabled, 'purchase_from_export' => $purchaseFromExport,
            'saved_at' => now()->toIso8601String()], JSON_THROW_ON_ERROR);
        if (! Storage::disk('local')->put(self::PATH, Crypt::encryptString($payload))) {
            throw new \RuntimeException('Не удалось сохранить ссылку выгрузки ТСК.');
        }
        @chmod(Storage::disk('local')->path(self::PATH), 0600);
    }

    /** «tsk-nasosy.by/vygruzka/…iJM.json»: enough to tell links apart, useless to anyone else. */
    public function masked(): string
    {
        $url = $this->url();

        return $url === '' ? '' : 'tsk-nasosy.by/vygruzka/…'.substr((string) preg_replace('~\.json$~', '', $url), -3).'.json';
    }
}
