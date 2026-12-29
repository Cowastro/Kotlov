<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Восемь карточек «Теплов и Сухов» показывали картинки чужого магазина с его водяным знаком. Отводам ставится
 * фото завода, как у остальных диаметров; бакам и задвижке — свои изображения по чертежам каталога завода.
 */
return new class extends Migration
{
    private const DIR = 'img/products/teplov-i-suhov/';

    private const ELBOW = 'img/products/teplov-ferrit-mono/21933.jpg';

    /** slug => [чужой файл, новый путь] */
    private const PHOTOS = [
        'teplov-i-suxov-otvod-45-om-r-430-05-d80-2s' => ['p21915-manual-1-edb45386.jpg', self::ELBOW],
        'teplov-i-suxov-otvod-45-om-r-430-05-d100-2s' => ['p21924-manual-1-edb45386.jpg', self::ELBOW],
        'teplov-i-suxov-siber-zadvizka-430-08-mc-black-t-kraski-600s-d115' => ['p21966-manual-1-212d7734.jpg', self::DIR.'zadvizhka-mc-black-115.jpg'],
        'bak-pechnoy-ovalnyiy-tis-ferrit-50-d115-115-430' => ['p11905-manual-1-ce2d22b9.jpg', self::DIR.'bak-pechnoy-50.jpg'],
        'bak-pechnoy-ovalnyiy-tis-standart-50-d115-115-304' => ['p11906-manual-1-ce2d22b9.jpg', self::DIR.'bak-pechnoy-50.jpg'],
        'bak-pechnoy-ovalnyiy-tis-standart-60-d115-115-304' => ['p11907-manual-1-ce2d22b9.jpg', self::DIR.'bak-pechnoy-60.jpg'],
        'bak-pechnoy-ovalnyiy-tis-ferrit-70-d115-115-430' => ['p11908-manual-1-ce2d22b9.jpg', self::DIR.'bak-pechnoy-70.jpg'],
        'bak-pechnoy-ovalnyiy-tis-standart-70-d115-115-304' => ['p11909-manual-1-ce2d22b9.jpg', self::DIR.'bak-pechnoy-70.jpg'],
    ];

    public function up(): void
    {
        foreach (self::PHOTOS as $slug => [$foreign, $own]) {
            $this->swap($slug, $foreign, $own);
        }
    }

    public function down(): void
    {
        foreach (self::PHOTOS as $slug => [$foreign, $own]) {
            $this->swap($slug, basename($own), 'img/products/manual-fix/'.$foreign);
        }
    }

    private function swap(string $slug, string $from, string $to): void
    {
        $product = DB::table('products')->where('slug', $slug)->first(['id', 'images']);
        if (! $product) {
            return;
        }

        $images = json_decode((string) $product->images, true);
        // Старые карточки хранят список дважды закодированным или одной строкой.
        if (is_string($images)) {
            $images = json_decode($images, true) ?? [$images];
        }
        if (! is_array($images)) {
            $images = array_filter([(string) $product->images]);
        }

        $new = array_map(fn ($path) => is_string($path) && basename($path) === $from ? $to : $path, $images);
        // Фото уже заменили вручную: его не трогаем.
        if ($new === $images) {
            return;
        }

        DB::table('products')->where('id', $product->id)->update([
            'images' => json_encode($new, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);
    }
};
