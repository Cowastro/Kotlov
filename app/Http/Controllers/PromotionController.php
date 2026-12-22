<?php

namespace App\Http\Controllers;

use App\Console\Commands\ApplyEcokaminOctoberSaleCommand;
use App\Models\Product;
use App\Support\Promotions\EcokaminPromotion;

class PromotionController extends Controller
{
    private const XO_SLUG = 'pelletnaya-gorelka-kotlov-xo-ceramic-pro-100-kvt';

    private const XO_EVO_SLUG = 'pelletnaya-gorelka-kotlov-xo-evo-18-kvt-eb140';

    private const HOTTA_20_SLUG = 'pelletnaya-gorelka-hotta-ceramik-20-kvt-komplekt-1';

    private const HOTTA_30_SLUG = 'pelletnaya-gorelka-hotta-ceramik-30-kvt-komplekt-3';

    public function index()
    {
        $title = 'Акции на отопительное оборудование | KOTLOV';
        $description = 'Действующие акции и специальные предложения KOTLOV на отопительное оборудование с доставкой и инженерным подбором по Беларуси.';
        $canonical = 'https://kotlov.by/akcii';
        $ogImage = asset('img/promotions/kotlov-xo-ceramic-pro-real-firebox.jpg');

        $evoProduct = Product::query()
            ->active()
            ->notArchived()
            ->with(['category', 'brand'])
            ->where('slug', self::XO_EVO_SLUG)
            ->first();

        $hottaProducts = Product::query()
            ->active()
            ->notArchived()
            ->with(['category', 'brand'])
            ->whereIn('slug', [self::HOTTA_20_SLUG, self::HOTTA_30_SLUG])
            ->orderBy('price')
            ->get();

        $saleProducts = Product::query()
            ->active()
            ->notArchived()
            ->withSupplierChannels()
            ->where('is_sale', true)
            ->whereIn('slug', Product::PUBLIC_SALE_SLUGS)
            ->whereNotIn('slug', [self::XO_SLUG, self::XO_EVO_SLUG, self::HOTTA_20_SLUG, self::HOTTA_30_SLUG])
            ->with(['category', 'brand'])
            ->orderByDesc('is_featured')
            ->orderByDesc('updated_at')
            ->limit(8)
            ->get();

        $ecokaminSaleCount = Product::query()->active()->notArchived()->inActiveSaleCampaign(ApplyEcokaminOctoberSaleCommand::CAMPAIGN)->count();
        $clearanceCount = Product::query()->active()->notArchived()->clearance()->count();

        $giftProduct = EcokaminPromotion::giftProduct();

        return view('pages.promotions', compact('giftProduct', 'title', 'description', 'canonical', 'ogImage', 'evoProduct', 'hottaProducts', 'saleProducts', 'ecokaminSaleCount', 'clearanceCount'));
    }

    public function ecokamin()
    {
        $products = self::ecokaminSaleProducts();
        if ($products->isEmpty()) {
            return redirect()->route('promotions.index');
        }

        $isBavaria = fn (Product $product): bool => EcokaminPromotion::seriesOf($product) === 'бавария' || str_contains(mb_strtolower($product->name), 'деревеньк');
        // Fireboxes grouped by series in the order of the manufacturer banners.
        $fireboxProducts = $products->filter(fn (Product $product): bool => EcokaminPromotion::isFirebox($product))
            ->sortBy(fn (Product $product): string => array_search(EcokaminPromotion::seriesOf($product, EcokaminPromotion::FIREBOX_SERIES), EcokaminPromotion::FIREBOX_SERIES, true).str_pad((string) (int) $product->price, 9, '0', STR_PAD_LEFT))
            ->values();
        $bavariaProducts = $products->filter($isBavaria)->values();
        $fireplaceProducts = $products->reject(fn (Product $product): bool => EcokaminPromotion::isFirebox($product) || $isBavaria($product))->values();
        $endsAt = EcokaminPromotion::endsAt();
        $title = 'Акция ЭкоКамин: скидки до 30% на камины, топки и печи-камины | KOTLOV';
        $description = 'Угловые левые камины Прага −30%, Мадрид и Мюнхен Гигант, Родос 800/900, Деревенька −25%, топки Вега и Дельта до −28%, Альфа до −25%, камины Мадрид, Рио, Крит, Эклипс −20%, Мюнхен, Три стекла и печи-камины Бавария −15% до '.$endsAt->format('d.m.Y').'. Цены на сайте уже со скидкой, доставка по Беларуси.';
        $canonical = 'https://kotlov.by/akcii/ecokamin-skidki';

        $giftProduct = EcokaminPromotion::giftProduct();

        return view('pages.promotion-ecokamin', compact('giftProduct', 'fireboxProducts', 'fireplaceProducts', 'bavariaProducts', 'endsAt', 'title', 'description', 'canonical'));
    }

    /**
     * «Распродажа»: the published products marked for the section in the admin (is_sale + sale_campaign
     * rasprodazha). Drafts (inactive cards) are not shown. Empty section: the page stays, without indexing.
     */
    public function clearance()
    {
        $products = self::clearanceProducts();
        $title = 'Распродажа каминов и печей — остатки и единичные экземпляры | KOTLOV';
        $description = 'Распродажа KOTLOV: камины, печи и оборудование из остатков и единичных экземпляров по сниженной цене в BYN. Наличие и доставку подтверждает менеджер.';
        $canonical = 'https://kotlov.by/rasprodazha';

        return view('pages.promotion-clearance', compact('products', 'title', 'description', 'canonical'));
    }

    public static function clearanceProducts()
    {
        return Product::query()
            ->active()
            ->notArchived()
            ->withSupplierChannels()
            ->with(['category', 'brand'])
            ->clearance()
            ->orderBy('sort_order')
            ->orderBy('price')
            ->get();
    }

    /** Products of the running ЭкоКамин promotion, cheapest first. */
    public static function ecokaminSaleProducts()
    {
        return Product::query()
            ->active()
            ->notArchived()
            ->withSupplierChannels()
            ->with(['category', 'brand'])
            ->inActiveSaleCampaign(ApplyEcokaminOctoberSaleCommand::CAMPAIGN)
            ->orderBy('price')
            ->get();
    }

    public function xoEvo26()
    {
        $product = Product::query()
            ->active()
            ->notArchived()
            ->with(['category', 'brand'])
            ->where('slug', self::XO_EVO_SLUG)
            ->firstOrFail();

        $discountPercent = $product->discount_percent ?: 20;
        $saving = max(0, (float) ($product->price_old ?: 6400) - (float) $product->price);
        $stockCount = (int) ($product->stock_qty ?: 2);
        $title = 'Распродажа KOTLOV XO EVO 26 кВт — скидка 20%, 2 штуки в наличии';
        $description = 'KOTLOV XO EVO 26 кВт EB140 со скидкой 20%: две горелки в наличии, сменная топка AISI 310S, самоочистка, керамический розжиг и инженерный подбор.';
        $canonical = 'https://kotlov.by/akcii/kotlov-xo-evo-26';
        $ogImage = asset('img/promotions/kotlov-xo-evo-26-stock-cover.jpg');
        $ogImageSecure = $ogImage;
        $ogImageWidth = 2048;
        $ogImageHeight = 1536;
        $ogImageType = 'image/jpeg';

        $faq = [
            'Сколько горелок участвует в распродаже?' => 'В наличии две KOTLOV XO EVO 26 кВт EB140. Это фактический складской остаток, а не предварительный заказ. Акция завершается после продажи этих двух горелок.',
            'Для какой площади подходит EVO 26 кВт?' => 'Производитель указывает ориентир 100–300 м². Окончательно мощность подбирают по теплопотерям здания, режиму отопления и параметрам существующего котла.',
            'Можно ли поставить горелку в существующий котёл?' => 'Да, если подходят топка, дверца, противодавление и дымоход. Инженер проверит совместимость и при необходимости рассчитает переходной фланец или новую дверцу.',
            'Как работает самоочистка?' => 'Подпружиненный верхний колосник очищает основной колосник и помогает сохранять проход воздуха. Система уменьшает ручное обслуживание, но не отменяет очистку котла и зольника.',
            'Что входит в комплект?' => 'Горелка EVO 26 кВт EB140, контроллер XO-1.0S, шнек подачи топлива, поворотное колено, плавкий гофрированный рукав с хомутами, кабели и эксплуатационная документация.',
            'Почему топка называется сменной?' => 'Камера сгорания выполнена отдельным узлом из жаропрочной стали AISI 310S. При естественном износе её можно заменить без покупки новой горелки целиком.',
        ];

        $schemaJson = json_encode([
            [
                '@context' => 'https://schema.org',
                '@type' => 'Product',
                'name' => $product->name,
                'image' => [$ogImage, $product->image_url],
                'description' => $description,
                'sku' => $product->sku,
                'brand' => ['@type' => 'Brand', 'name' => 'KOTLOV'],
                'offers' => [
                    '@type' => 'Offer',
                    'url' => $canonical,
                    'priceCurrency' => 'BYN',
                    'price' => (string) $product->price,
                    'availability' => 'https://schema.org/InStock',
                    'inventoryLevel' => ['@type' => 'QuantitativeValue', 'value' => $stockCount],
                ],
            ],
            [
                '@context' => 'https://schema.org',
                '@type' => 'VideoObject',
                'name' => 'KOTLOV XO EVO — пеллетная горелка нового поколения',
                'description' => 'Видеообзор конструкции и работы пеллетной горелки KOTLOV XO EVO.',
                'thumbnailUrl' => ['https://i.ytimg.com/vi/v7n7WoDPUTA/maxresdefault.jpg'],
                'uploadDate' => '2025-11-20T05:03:21-08:00',
                'embedUrl' => 'https://www.youtube.com/embed/v7n7WoDPUTA?start=67',
            ],
            [
                '@context' => 'https://schema.org',
                '@type' => 'FAQPage',
                'mainEntity' => collect($faq)->map(fn (string $answer, string $question) => [
                    '@type' => 'Question',
                    'name' => $question,
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer],
                ])->values()->all(),
            ],
            [
                '@context' => 'https://schema.org',
                '@type' => 'BreadcrumbList',
                'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => 'Главная', 'item' => 'https://kotlov.by'],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => 'Акции', 'item' => 'https://kotlov.by/akcii'],
                    ['@type' => 'ListItem', 'position' => 3, 'name' => 'KOTLOV XO EVO 26 кВт', 'item' => $canonical],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return view('pages.promotion-xo-evo-26', compact(
            'product', 'discountPercent', 'saving', 'stockCount',
            'title', 'description', 'canonical', 'ogImage', 'ogImageSecure',
            'ogImageWidth', 'ogImageHeight', 'ogImageType', 'faq', 'schemaJson'
        ));
    }

    public function hottaCeramik()
    {
        $products = Product::query()
            ->active()
            ->notArchived()
            ->with(['category', 'brand'])
            ->whereIn('slug', [self::HOTTA_20_SLUG, self::HOTTA_30_SLUG])
            ->orderBy('price')
            ->get();

        abort_if($products->count() !== 2, 404);

        $product20 = $products->firstWhere('slug', self::HOTTA_20_SLUG);
        $product30 = $products->firstWhere('slug', self::HOTTA_30_SLUG);
        $title = 'Распродажа HOTTA Ceramik 20 и 30 кВт с Wi‑Fi-контроллером';
        $description = 'HOTTA Ceramik 20 кВт — 1 штука за 4 300 BYN; 30 кВт — 3 штуки за 4 600 BYN. Самоочистка, современный контроллер XO со встроенным Wi‑Fi, шнек, гарантия и инженерный подбор.';
        $canonical = 'https://kotlov.by/akcii/hotta-ceramik-20-30';
        $ogImage = asset('img/promotions/hotta-ceramik/hotta-20-1.jpg');
        $ogImageSecure = $ogImage;
        $ogImageWidth = 1280;
        $ogImageHeight = 713;
        $ogImageType = 'image/jpeg';

        $faq = [
            'Что входит в акционный комплект?' => 'Горелка HOTTA Ceramik выбранной мощности, современный контроллер XO со встроенным Wi‑Fi, шнек подачи, плавкий гофрированный рукав, датчики и эксплуатационная документация. Состав подключения уточняется после проверки котла.',
            'Можно ли установить горелку в существующий твердотопливный котёл?' => 'Да, если подходят мощность и геометрия топки, дверца, направление факела, герметичность котла и дымоход. Перед заказом инженер проверяет эти параметры по модели и фотографиям котла.',
            'Подходит ли горелка для агропеллеты и пеллет из лузги?' => 'Самоочищающиеся подвижные колосники и раздельная настройка подачи и воздуха дают больше возможностей для работы со сложным топливом. Возможность применения конкретной пеллеты определяется после пробной настройки: учитываются зольность, влажность, спекание золы и фактическая нагрузка.',
            'Что можно делать через Wi‑Fi?' => 'После подключения контроллера к сети можно видеть температуру котла и состояние системы, включать и выключать котёл, изменять заданную температуру и просматривать графики показаний. Набор данных зависит от подключённых датчиков.',
            'Почему серия называется HOTTA Ceramik?' => 'Это складские комплекты проверенной серии HOTTA Cyberia/Ceramik. В Беларуси оборудование ранее продавалось под брендом HOTTA; в основе — конструктивная линия OXI Ceramik, применявшаяся на объектах более десяти лет.',
            'Есть ли гарантия?' => 'Да. Горелки продаются KOTLOV с гарантией; точный срок и состав гарантийных обязательств указываются в документах поставки.',
        ];

        $schemaJson = json_encode([
            [
                '@context' => 'https://schema.org',
                '@type' => 'ItemList',
                'name' => 'Распродажа HOTTA Ceramik',
                'itemListElement' => $products->values()->map(fn (Product $product, int $index) => [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'item' => [
                        '@type' => 'Product',
                        'name' => $product->name,
                        'image' => [$product->image_url],
                        'sku' => $product->sku,
                        'brand' => ['@type' => 'Brand', 'name' => 'HOTTA'],
                        'offers' => [
                            '@type' => 'Offer',
                            'url' => 'https://kotlov.by/pelletnye-gorelki/'.$product->slug,
                            'priceCurrency' => 'BYN',
                            'price' => (string) $product->price,
                            'availability' => 'https://schema.org/InStock',
                        ],
                    ],
                ])->all(),
            ],
            [
                '@context' => 'https://schema.org',
                '@type' => 'FAQPage',
                'mainEntity' => collect($faq)->map(fn (string $answer, string $question) => [
                    '@type' => 'Question',
                    'name' => $question,
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer],
                ])->values()->all(),
            ],
            [
                '@context' => 'https://schema.org',
                '@type' => 'BreadcrumbList',
                'itemListElement' => [
                    ['@type' => 'ListItem', 'position' => 1, 'name' => 'Главная', 'item' => 'https://kotlov.by'],
                    ['@type' => 'ListItem', 'position' => 2, 'name' => 'Акции', 'item' => 'https://kotlov.by/akcii'],
                    ['@type' => 'ListItem', 'position' => 3, 'name' => 'HOTTA Ceramik 20 и 30 кВт', 'item' => $canonical],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return view('pages.promotion-hotta-ceramik', compact(
            'products', 'product20', 'product30', 'title', 'description', 'canonical',
            'ogImage', 'ogImageSecure', 'ogImageWidth', 'ogImageHeight', 'ogImageType',
            'faq', 'schemaJson'
        ));
    }
}
