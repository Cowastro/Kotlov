<?php

use App\Models\Product;
use App\Support\Promotions\EcokaminPromotion;
use App\Support\Suppliers\EcokaminChannel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «Новогодний подарок» of ЭкоКамин (letter of 18.12.2026, CRM thread 157): Камин МАДРИД на дровнике Гигант слева
 * графит, чёрный шамот, KM215GLB — 149 990 ₽ instead of 274 990 ₽ (−45 %), dealer price 110 000 ₽, until 15.01.2027.
 * Its own campaign, because the December one ends on 31.12. The rouble prices are converted at the rate of the twin
 * card in black, which has the same regular price; catalog:expire-sale-campaigns restores the regular price.
 */
return new class extends Migration
{
    private const REGULAR_RUB = 274990;

    private const PROMO_RUB = 149990;

    private const DEALER_RUB = 110000;

    public function up(): void
    {
        if (! Schema::hasColumn('products', 'sale_ends_at') || ! ($supplierId = EcokaminChannel::supplierId())) {
            return;
        }
        $endsAt = CarbonImmutable::parse(EcokaminPromotion::GIFT_ENDS_AT, 'Europe/Minsk')->utc();
        $product = Product::query()->where('slug', EcokaminPromotion::GIFT_SLUG)->first();
        $regular = (float) Product::query()->where('slug', 'kamin-madrid-na-drovnike-gigant-sleva-podovyiy')->value('price_old');
        if (! $product || $regular <= 0 || $endsAt->isPast()) {
            return;
        }

        $product->forceFill([
            'price' => round($regular * self::PROMO_RUB / self::REGULAR_RUB, 2),
            'price_old' => $regular,
            'is_sale' => true,
            'sale_campaign' => EcokaminPromotion::GIFT_CAMPAIGN,
            'sale_ends_at' => $endsAt,
        ]);
        if (mb_strlen(trim(strip_tags((string) $product->content))) < 50) {
            $product->content = self::content();
        }
        if (blank($product->short_description)) {
            $product->short_description = 'Камин на дровнике с угловым остеклением слева: цвет графит, чёрный шамот, 8 кВт, КПД 80 %, вторичный дожиг, встроенная шиберная заслонка, патрубок 200 мм.';
        }
        $product->save();

        DB::table('supplier_products')->where('supplier_id', $supplierId)->where('product_id', $product->id)->where('supplier_article', 'KM215GLB')->update([
            'price' => self::DEALER_RUB, 'currency' => EcokaminChannel::CURRENCY, 'currency_rate' => round($regular / self::REGULAR_RUB, 6),
            'price_byn' => round($regular * self::DEALER_RUB / self::REGULAR_RUB, 2), 'updated_at' => now(),
        ]);
        Cache::forget('home:data:v6');
        EcokaminPromotion::forget();
    }

    private static function content(): string
    {
        return '<p>Камин <strong>МАДРИД на дровнике Гигант слева</strong> в цвете графит — дровяной камин ЭкоКамин с большими стёклами и вместительной нишей для дров под топкой. Огонь виден с нескольких сторон, боковое стекло расположено слева.</p>'
            .'<ul><li>Мощность — 8 кВт, КПД — 80 %.</li>'
            .'<li>Топка выложена литьевым чёрным шамотом, горение подовое.</li>'
            .'<li>Система вторичного дожига и «чистое стекло».</li>'
            .'<li>Встроенная шиберная заслонка, подача воздуха на горение регулируется.</li>'
            .'<li>Подача воздуха извне через патрубок 150 мм.</li>'
            .'<li>Дымоход диаметром 200 мм, подключение сверху или сверху сзади.</li></ul>'
            .'<p>Размеры камина — 1300×580×2529 мм (ширина, глубина, высота), вес — 205 кг. Перед заказом проверьте высоту потолка и несущую способность пола; менеджер KOTLOV поможет подобрать дымоход и монтаж.</p>';
    }

    public function down(): void
    {
        // catalog:expire-sale-campaigns restores the regular price; the texts stay.
    }
};
