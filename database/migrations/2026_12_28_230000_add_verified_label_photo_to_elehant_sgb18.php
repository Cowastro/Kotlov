<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Элехант СГБ-1,8: на главном фото карточки появляется ярлычок «Поверен в РБ», остальные фото не меняются.
 */
return new class extends Migration
{
    private const SLUG = 'schetchik-gaza-bytovoj-yelexant-sgb-18';

    private const PHOTO = 'img/products/elehant/sgb-1-8-poveren-v-rb.jpg';

    private const ORIGINAL = 'product/007/007059/295-sgb1.jpg';

    public function up(): void
    {
        $this->rewrite(fn (array $images) => [self::PHOTO, ...$images]);
    }

    public function down(): void
    {
        $this->rewrite(fn (array $images) => [self::ORIGINAL, ...$images]);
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

        $rest = array_values(array_filter($images, fn ($path) => ! in_array(basename((string) $path), [basename(self::PHOTO), basename(self::ORIGINAL)], true)));

        DB::table('products')->where('id', $product->id)->update([
            'images' => json_encode($build($rest), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);
    }
};
