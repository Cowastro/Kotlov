<?php

namespace App\Http\Controllers;

use App\Models\BlogPost;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Services\ChimneyBundlePromotion;
use App\Services\HeatPumpProductPresenter;
use App\Services\Installers\ProductInstallerPlacements;
use App\Services\ProductPopularityService;
use App\Services\ProductVariantSelector;
use App\Services\PumpProductCheck;
use App\Services\SaunaStoveFilterNormalizer;
use App\Services\SeoMetadataBuilder;
use App\Support\Catalog\BelomoOfficialMeterSpecs;
use App\Support\Catalog\BoilerCatalog;
use App\Support\Catalog\BoilerSpecifications;
use App\Support\Catalog\ElectricFireplaceNavigation;
use App\Support\Catalog\FireboxSpecifications;
use App\Support\Catalog\FireplaceSpecifications;
use App\Support\Catalog\GasMeterSelectionGuide;
use App\Support\Catalog\HeaterCatalog;
use App\Support\Catalog\HeaterEquipment;
use App\Support\Catalog\HouseholdPumpFacts;
use App\Support\Catalog\ProductAccessories;
use App\Support\Catalog\PumpCatalog;
use App\Support\Catalog\PumpProductCopy;
use App\Support\Catalog\RadiatorCatalog;
use App\Support\Catalog\TdPumpSpecifications;
use App\Support\Catalog\WaterHeaterCatalog;
use App\Support\ProductCanonicalUrl;
use Illuminate\Support\Facades\Log;

class ProductController extends Controller
{
    private const CANONICAL_BASE = ProductCanonicalUrl::BASE;

    public function show(string $category, string $productOrSubcategory, ?string $product = null)
    {
        $productSlug = $product ?? $productOrSubcategory;

        // Проверяем не является ли последний сегмент URL слагом категории
        $lastSegment = $product ?? $productOrSubcategory;
        $maybeCategory = Category::where('slug', $lastSegment)->first();
        if ($maybeCategory) {
            if ($maybeCategory->is_active) {
                return app(CatalogController::class)->show($maybeCategory->slug);
            }
            $parentSlug = $maybeCategory->parent?->slug ?? null;

            return redirect($parentSlug ? '/'.$parentSlug : '/', 301);
        }

        $canPreviewInactive = request()->boolean('admin-preview')
            && auth()->user()?->is_active
            && auth()->user()?->isManager();

        $product = Product::where('slug', $productSlug)
            ->when(! $canPreviewInactive, fn ($query) => $query
                ->where(fn ($q) => $q->where('is_active', true)->orWhere('is_archived', true)))
            ->withSupplierChannels()
            ->with([
                'category.parent',
                'brand',
                'reviews' => fn ($q) => $q->where('is_approved', true)->latest()->limit(10),
            ])
            ->firstOrFail();

        if ($product->merged_into_product_id) {
            $canonicalProduct = Product::with('category:id,slug')->findOrFail($product->merged_into_product_id);
            abort_unless($canonicalProduct->category, 404);

            return redirect('/'.$canonicalProduct->category->slug.'/'.$canonicalProduct->slug, 301);
        }

        $productCategory = $product->category;

        if (! $productCategory) {
            Log::warning('Product page requested for product without category', [
                'product_id' => $product->id,
                'product_slug' => $product->slug,
                'requested_category' => $category,
                'requested_product' => $productSlug,
                'url' => request()->fullUrl(),
            ]);

            abort(404);
        }

        $canonicalPath = ProductCanonicalUrl::path($product);
        $currentPath = '/'.trim(request()->path(), '/');

        if ($currentPath !== $canonicalPath && ! request()->attributes->get('allow_single_slug_product')) {
            return redirect($canonicalPath, 301);
        }

        // Атрибуты товара для вкладки "Характеристики"
        $attributeValues = ProductAttributeValue::where('product_id', $product->id)
            ->with(['attribute', 'option'])
            ->whereHas('attribute', fn ($q) => $q
                ->where('in_product', true)
                ->whereNotIn('name', Product::supplierTechnicalAttributeNames()))
            ->orderBy('attribute_id')
            ->get()
            ->filter(fn ($value) => $value->hasDisplayValue())
            ->unique(fn ($val) => mb_strtolower(trim($val->attribute->name ?? '')))
            ->values();
        $fireplaceSpecs = match ($productCategory->slug) {
            'pechi-kaminy' => FireplaceSpecifications::details($product, $attributeValues),
            'elektrokamini' => FireplaceSpecifications::electricDetails($product, $attributeValues),
            default => null,
        };

        $productCardSpecs = [];
        $manufacturerPump = in_array($productCategory->slug, PumpCatalog::MANUFACTURER_CATEGORIES, true);
        $pumpDetailDocument = null;
        $pumpSupplierSpecs = [];
        $tdPumpRow = TdPumpSpecifications::sourceRow($product);
        if ($manufacturerPump) {
            $catalog = app(PumpCatalog::class);
            $pumpFacts = $catalog->productFacts($product, $productCategory->slug, $catalog->dimensions($productCategory->slug));
            $productCardSpecs = $pumpFacts['card'];
            $fireplaceSpecs = $pumpFacts['details'];
            $pumpDetailDocument = HouseholdPumpFacts::document($product, $productCategory->slug);
            if (! $pumpDetailDocument) {
                $pumpSupplierSpecs = $tdPumpRow !== null ? TdPumpSpecifications::details($product, $tdPumpRow) : [];
                if ($pumpSupplierSpecs !== []) {
                    $fireplaceSpecs = $pumpSupplierSpecs;
                }
            }
        } elseif ($tdPumpRow !== null) {
            $pumpSupplierSpecs = TdPumpSpecifications::details($product, $tdPumpRow);
            $fireplaceSpecs = $pumpSupplierSpecs;
        }
        $heaterEquipment = HeaterEquipment::details($product);
        $installerPlacementsService = app(ProductInstallerPlacements::class);
        $installerCity = $installerPlacementsService->currentCity(request());
        $installerPlacements = $installerPlacementsService->forProduct($product, $installerCity);
        if ($manufacturerPump && ! $pumpDetailDocument && $pumpSupplierSpecs === []) {
            $fireplaceSpecs = [];
        }
        $pumpCopy = ($manufacturerPump || $tdPumpRow !== null)
            ? PumpProductCopy::make($product, $productCategory->slug, $fireplaceSpecs ?? [], $tdPumpRow['description'] ?? '')
            : null;
        $heaterEquipmentGroups = HeaterEquipment::relatedGroups($product, $heaterEquipment);
        if (isset(HeaterCatalog::NAMES[$productCategory->slug])) {
            $catalog = app(HeaterCatalog::class);
            $productCardSpecs = $catalog->productFacts($product, $productCategory->slug, $catalog->dimensions($productCategory->slug))['card'];
            $fireplaceSpecs = $catalog->details($product, $attributeValues);
        }
        if (isset(RadiatorCatalog::NAMES[$productCategory->slug])) {
            $catalog = app(RadiatorCatalog::class);
            $product = $catalog->forDisplay($product);
            $productCardSpecs = $catalog->productFacts($product, $productCategory->slug, $catalog->dimensions($productCategory->slug))['card'];
            $fireplaceSpecs = $catalog->details($product, $attributeValues);
        }
        $boilerSlug = $productCategory->slug;
        if ($boilerSlug !== 'kotly' && isset(BoilerCatalog::NAMES[$boilerSlug])) {
            $product->loadMissing(['allAttributeValues.attribute', 'allAttributeValues.option']);
            $specifications = app(BoilerSpecifications::class);
            $productCardSpecs = $specifications->catalogFacts($product, $boilerSlug, $specifications->dimensions($boilerSlug))['card'];
        }

        if (WaterHeaterCatalog::name($productCategory->slug) !== null) {
            $product->loadMissing(['allAttributeValues.attribute', 'allAttributeValues.option']);
            $catalog = app(WaterHeaterCatalog::class);
            $productCardSpecs = $catalog->productFacts($product, $productCategory->slug, $catalog->dimensions($productCategory->slug))['card'];
        }

        if (in_array($productCategory->slug, SaunaStoveFilterNormalizer::CATEGORIES, true)) {
            $product->loadMissing(['allAttributeValues.attribute', 'allAttributeValues.option']);
            $normalizer = app(SaunaStoveFilterNormalizer::class);
            if ($volume = $normalizer->steamRoomVolume($product)) {
                $productCardSpecs['Объём парной'] = $normalizer->steamRoomVolumeLabel($volume);
            }
        }

        if ($productCategory->slug === FireboxSpecifications::CATEGORY) {
            $product->loadMissing(['allAttributeValues.attribute', 'allAttributeValues.option']);
            $productCardSpecs = app(FireboxSpecifications::class)->facts($product)['card'];
        }

        $showCompatibleInserts = $productCategory->slug === 'oblicovki';
        $compatibleElectricProducts = match ($productCategory->slug) {
            'elektrokamini' => ElectricFireplaceNavigation::compatiblePortals($product),
            'oblicovki' => ElectricFireplaceNavigation::compatibleInserts($product),
            default => collect(),
        };

        $productAccessoryLinks = ProductAccessories::forProduct($product);
        $compatibleModelLinks = ProductAccessories::forProduct($product, true);

        // Похожие товары
        $relatedProducts = Product::where('category_id', $product->category_id)
            ->where('id', '!=', $product->id)
            ->orderable()
            ->withSupplierChannels()
            ->with(['category', 'brand'])
            ->inRandomOrder()
            ->limit(8)
            ->get();

        $chimneyPromotion = app(ChimneyBundlePromotion::class);
        $showsChimneyOffer = $chimneyPromotion->productIsEligibleEquipment($product);
        $chimneyOutletDiameter = $showsChimneyOffer && $product->is_active && ! $product->is_archived
            ? $chimneyPromotion->equipmentOutletDiameter($product)
            : null;
        // A chimney part: point to the calculator that assembles the whole kit.
        $isChimneyProduct = $chimneyPromotion->productIsChimney($product);
        $chimneyProducts = $showsChimneyOffer
            ? $chimneyPromotion->recommendedChimneys(8)
            : collect();

        $analogProducts = $product->analogProducts()
            ->orderable()
            ->withSupplierChannels()
            ->with(['category', 'brand'])
            ->get()
            ->merge($product->analogOfProducts()
                ->orderable()
                ->withSupplierChannels()
                ->with(['category', 'brand'])
                ->get())
            ->unique('id')
            ->take(12)
            ->values();

        app(ProductPopularityService::class)->recordView($product, request());

        $reviews = $product->reviews;
        $variantSelector = app(ProductVariantSelector::class)->forProduct($product);
        $verifiedGasMeter = GasMeterSelectionGuide::verifiedSpecs($product->slug);
        $gasMeterGuide = $verifiedGasMeter === null ? GasMeterSelectionGuide::forProduct($product) : null;
        if ($verifiedGasMeter !== null) {
            $productCardSpecs = $verifiedGasMeter['card'];
        }
        if ($productCategory->slug === 'schetchiki-gaza' && ($officialMeter = BelomoOfficialMeterSpecs::forProduct($product)) !== null) {
            $fireplaceSpecs = $officialMeter['specs'];
            $productCardSpecs = $officialMeter['card'];
        }

        // SEO
        $sharedCityIn = view()->shared('cityIn');
        $cityIn = $sharedCityIn ?: 'в Беларуси';

        $seo = app(SeoMetadataBuilder::class);
        $replaceCityIn = fn (?string $text): ?string => $seo->replaceCity($text, $cityIn);
        $brandName = trim((string) ($product->brand?->name ?? ''));
        $nameFull = $seo->productName($product);
        $title = $seo->productTitle($product, $cityIn);
        $seoHighlights = $attributeValues
            ->map(function (ProductAttributeValue $value): ?string {
                $name = trim((string) ($value->attribute?->name ?? ''));
                $displayValue = trim((string) $value->display_value);

                if ($name === '' || $displayValue === '') {
                    return null;
                }

                return $name.': '.$displayValue;
            })
            ->filter()
            ->values();

        if (isset(RadiatorCatalog::NAMES[$productCategory->slug])) {
            $seoHighlights = collect($fireplaceSpecs)->map(fn ($value, $label) => $label.': '.$value)->values();
        }
        if ($pumpCopy !== null) {
            $seoHighlights = collect($pumpCopy['highlights']);
        }
        $seoProduct = $product;
        if ($pumpCopy !== null) {
            // Generate metadata from the reviewed fields, not an older imported claim.
            $seoProduct = clone $product;
            $seoProduct->meta_description = null;
        }
        $description = $verifiedGasMeter['description'] ?? $seo->productDescription($seoProduct, $cityIn, $seoHighlights);

        $keywords = $replaceCityIn($product->meta_keywords)
            ?: ($nameFull.', купить '.mb_strtolower($nameFull).', цена, '.$cityIn);

        // Replace %city% placeholders in product body content too
        if ($product->content) {
            $product->content = $replaceCityIn($product->content);
        }

        // Product data is shared by all city subdomains. The primary-domain
        // canonical prevents every city host from competing with the same card.
        $canonicalBase = self::CANONICAL_BASE;
        $canonical = $canonicalBase.$canonicalPath;

        $firstImage = $product->imageUrl(0);
        $ogImageRaw = $firstImage ?: asset('img/og/kotlov-default.jpg');
        // og:image и Schema.org требуют абсолютный URL
        $ogImage = str_starts_with($ogImageRaw, '/') ? 'https://kotlov.by'.$ogImageRaw : $ogImageRaw;

        // Schema.org Product
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $nameFull,
            'url' => $canonical,
        ];

        // Optional Merchant listings identifier: preserve valid SKUs verbatim.
        // Google Rich Results Test confirms that 50 characters pass and 51 warn.
        // Do not truncate identifiers or substitute an unrelated database ID.
        $schemaSku = $product->sku;
        if (is_string($schemaSku) && mb_check_encoding($schemaSku, 'UTF-8')
            && mb_strlen($schemaSku, 'UTF-8') >= 1 && mb_strlen($schemaSku, 'UTF-8') <= 50
            && preg_match('/[\p{Z}\p{C}]/u', $schemaSku) === 0) {
            $schema['sku'] = $schemaSku;
        }

        if (filled($product->sku)) {
            $schema['mpn'] = (string) $product->sku;
        }

        $schemaDescription = $pumpCopy !== null ? $product->name.'. '.implode(' ', array_filter([
            $pumpCopy['intro'], $pumpCopy['parameters'], $pumpCopy['selection'],
        ])) : trim(strip_tags((string) (
            $product->short_description
                ?: $product->content
                ?: $description
        )));
        if ($schemaDescription !== '') {
            $schema['description'] = mb_substr($schemaDescription, 0, 5000);
        }
        if ($firstImage) {
            $schema['image'] = $ogImage;
        }
        if (mb_strlen(trim($brandName)) >= 2) {
            $schema['brand'] = ['@type' => 'Brand', 'name' => $brandName];
        }
        if ($product->hasVerifiedPublicPrice() && ! $product->is_archived) {
            $availability = match ($product->publicAvailabilityStatus()) {
                Product::AVAILABILITY_IN_STOCK => 'https://schema.org/InStock',
                Product::AVAILABILITY_CHECK => 'https://schema.org/LimitedAvailability',
                default => 'https://schema.org/OutOfStock',
            };

            $schema['offers'] = [
                '@type' => 'Offer',
                'price' => (string) $product->price,
                'priceCurrency' => 'BYN',
                'availability' => $availability,
                'url' => $canonical,
                'shippingDetails' => [
                    '@type' => 'OfferShippingDetails',
                    'shippingDestination' => [
                        '@type' => 'DefinedRegion',
                        'addressCountry' => 'BY',
                    ],
                    'shippingRate' => [
                        '@type' => 'MonetaryAmount',
                        'value' => (string) config('shop.delivery_methods.transport.price', 60),
                        'currency' => 'BYN',
                    ],
                    'deliveryTime' => [
                        '@type' => 'ShippingDeliveryTime',
                        'handlingTime' => [
                            '@type' => 'QuantitativeValue',
                            'minValue' => 0,
                            'maxValue' => 1,
                            'unitCode' => 'DAY',
                        ],
                        'transitTime' => [
                            '@type' => 'QuantitativeValue',
                            'minValue' => 2,
                            'maxValue' => 5,
                            'unitCode' => 'DAY',
                        ],
                    ],
                ],
                'hasMerchantReturnPolicy' => [
                    '@type' => 'MerchantReturnPolicy',
                    'applicableCountry' => 'BY',
                    'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
                    'merchantReturnDays' => 14,
                    'returnMethod' => 'https://schema.org/ReturnByMail',
                    'returnFees' => 'https://schema.org/ReturnFeesCustomerResponsibility',
                ],
            ];
        }

        $approvedReviews = $reviews->filter(fn ($review) => (bool) $review->is_approved);
        if ($approvedReviews->isNotEmpty()) {
            $averageRating = round((float) $approvedReviews->avg('rating'), 1);
            $schema['aggregateRating'] = [
                '@type' => 'AggregateRating',
                'ratingValue' => $averageRating,
                'reviewCount' => $approvedReviews->count(),
                'bestRating' => 5,
                'worstRating' => 1,
            ];

            $schema['review'] = $approvedReviews->take(5)->map(fn ($review) => [
                '@type' => 'Review',
                'author' => [
                    '@type' => 'Person',
                    'name' => $review->author_name ?: 'Покупатель',
                ],
                'datePublished' => optional($review->created_at)->toDateString(),
                'reviewBody' => $review->text,
                'reviewRating' => [
                    '@type' => 'Rating',
                    'ratingValue' => (int) $review->rating,
                    'bestRating' => 5,
                    'worstRating' => 1,
                ],
            ])->values()->all();
        }

        // BreadcrumbList
        $categorySchemaName = trim((string) ($productCategory->name ?: $productCategory->slug));
        $productSchemaName = trim((string) ($nameFull ?: $product->name ?: $product->slug));

        $breadcrumbs = [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Главная',      'item' => $canonicalBase.'/'],
            ['@type' => 'ListItem', 'position' => 2, 'name' => $categorySchemaName, 'item' => $canonicalBase.'/'.$productCategory->slug],
            ['@type' => 'ListItem', 'position' => 3, 'name' => $productSchemaName,      'item' => $canonical],
        ];
        $breadcrumbSchema = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $breadcrumbs,
        ];

        $schemaJson = json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $breadcrumbJson = json_encode($breadcrumbSchema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // Historical links can still reach active rows that are deliberately
        // hidden from both the catalogue and sitemap (no price / unavailable).
        // Keep following their links, but do not let these low-value pages
        // consume the product indexing budget.
        $robots = $product->canBeOrdered() ? null : 'noindex, follow';

        $heatPumpGuides = collect();
        $compatibleHeatPumpParts = collect();
        if (in_array($productCategory->slug, HeatPumpProductPresenter::PUMP_CATEGORIES, true)) {
            $product->loadMissing(['allAttributeValues.attribute', 'allAttributeValues.option']);
            $heatPumpPresenter = app(HeatPumpProductPresenter::class);
            $productCardSpecs = $heatPumpPresenter->catalogSpecs($product);

            if ($heatPumpPresenter->rtcModel($product) !== null) {
                $compatibleHeatPumpParts = Product::query()
                    ->where('slug', 'nasosnaia-gruppa-s-reguliatorami-regulus-cse-ir-14')
                    ->whereHas('category', fn ($query) => $query->where('slug', HeatPumpProductPresenter::PARTS))
                    ->orderable()
                    ->withSupplierChannels()
                    ->with(['category', 'brand'])
                    ->get();
            }
        }
        $heatPumpProfile = null;
        $kotlovHeatPumpModels = collect();
        if (in_array($productCategory->slug, ['teplovyie-nasosyi', 'teplovye-nasosy-vozduh-voda'], true)) {
            $heatPumpPresenter = app(HeatPumpProductPresenter::class);
            $heatPumpProfile = $heatPumpPresenter->build($product);

            if ($heatPumpProfile) {
                $kotlovHeatPumpModels = Product::query()
                    ->where('category_id', $productCategory->id)
                    ->orderable()
                    ->whereHas('brand', fn ($query) => $query->where('name', 'KOTLOV GE'))
                    ->with(['brand', 'category'])
                    ->get()
                    ->map(function (Product $model) use ($heatPumpPresenter): ?array {
                        $profile = $heatPumpPresenter->build($model);
                        if (! $profile) {
                            return null;
                        }

                        preg_match('/\d+(?:[,.]\d+)?/u', (string) ($profile['power'] ?? ''), $powerMatch);

                        return [
                            'product' => $model,
                            'profile' => $profile,
                            'power_value' => isset($powerMatch[0])
                                ? (float) str_replace(',', '.', $powerMatch[0])
                                : 999,
                        ];
                    })
                    ->filter()
                    ->sortBy('power_value')
                    ->values();
            }

            $isR290 = str_contains(mb_strtoupper($nameFull), 'R290');
            $guideOrder = $isR290
                ? [
                    'montazh-teplovogo-nasosa-16-kvt-r290-loshany',
                    'montazh-teplovogo-nasosa-kotlov-ge-16-kvt-r290-smolevichskiy-rayon',
                    'teplovoy-nasos-115-kvt-r290-ostroshitskiy-gorodok',
                    'teplovoy-nasos-kotlov-ge-24-kvt-r32-nareyki',
                    'montazh-teplovogo-nasosa-hotta-30-kvt-i-rezervnogo-pelletnogo-kotla-biotep-25',
                ]
                : [
                    'teplovoy-nasos-kotlov-ge-24-kvt-r32-nareyki',
                    'montazh-teplovogo-nasosa-hotta-30-kvt-i-rezervnogo-pelletnogo-kotla-biotep-25',
                    'teplovoy-nasos-115-kvt-r290-ostroshitskiy-gorodok',
                ];

            $heatPumpGuides = BlogPost::published()
                ->whereIn('slug', $guideOrder)
                ->get()
                ->sortBy(fn (BlogPost $post) => array_search($post->slug, $guideOrder, true))
                ->values();
        }

        $pumpProductCheck = app(PumpProductCheck::class)->forProduct($product);

        return view('pages.product', compact(
            'product',
            'pumpProductCheck',
            'attributeValues',
            'fireplaceSpecs', 'productCardSpecs', 'pumpDetailDocument', 'pumpSupplierSpecs', 'pumpCopy', 'manufacturerPump',
            'compatibleElectricProducts',
            'heaterEquipment', 'heaterEquipmentGroups',
            'installerPlacements', 'installerCity',
            'showCompatibleInserts',
            'relatedProducts', 'productAccessoryLinks', 'compatibleModelLinks',
            'showsChimneyOffer',
            'chimneyOutletDiameter',
            'isChimneyProduct',
            'chimneyProducts',
            'analogProducts',
            'reviews',
            'title',
            'description',
            'keywords',
            'canonical',
            'ogImage',
            'schemaJson',
            'breadcrumbJson',
            'robots',
            'heatPumpGuides',
            'heatPumpProfile',
            'kotlovHeatPumpModels',
            'variantSelector',
            'gasMeterGuide',
            'verifiedGasMeter',
            'compatibleHeatPumpParts',
        ));
    }
}
