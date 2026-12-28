<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Элехант СГБ-1,8: первым фото карточки — снимок с ярлычком «Поверен в РБ», прежние фото остаются следом.
 */
return new class extends Migration
{
    private const SLUG = 'schetchik-gaza-bytovoj-yelexant-sgb-18';

    private const PHOTO = 'img/products/elehant/sgb-1-8-poveren-v-rb.jpg';

    public function up(): void
    {
        $this->rewrite(fn (array $images) => [self::PHOTO, ...$images]);
    }

    public function down(): void
    {
        $this->rewrite(fn (array $images) => $images);
    }

    private function rewrite(callable $build): void
    {
        $product = DB::table('products')->where('slug', self::SLUG)->first(['id', 'images']);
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

        $rest = array_values(array_filter($images, fn ($path) => $path !== self::PHOTO));

        DB::table('products')->where('id', $product->id)->update([
            'images' => json_encode($build($rest), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);
    }
};
