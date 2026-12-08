<?php

namespace App\Http\Controllers;

use App\Models\Attribute;
use App\Models\BlogPost;
use App\Models\Brand;
use App\Models\Category;
use App\Models\PartnerBranch;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Services\ChimneyDiameterQuickFilter;
use App\Services\CategoryMetadataImage;
use App\Services\CityContactResolver;
use App\Services\SeoMetadataBuilder;
use App\Services\SaunaStoveFilterNormalizer;
use App\Services\StoveHeatingAreaNormalizer;
use App\Support\Catalog\ElectricFireplaceNavigation;
use App\Support\Catalog\FireplaceSpecifications;
use App\Support\Catalog\FireboxSpecifications;
use App\Support\CategoryNavigationGroups;
use App\Support\Promotions\EcokaminPromotion;
use App\Support\Catalog\BoilerCatalog;
use App\Services\HeatPumpProductPresenter;
use App\Support\Catalog\BoilerSpecifications;
use App\Support\Catalog\WaterHeaterCatalog;
use App\Support\Catalog\HeaterCatalog;
use App\Support\Catalog\RadiatorCatalog;
use App\Support\Catalog\CatalogSearch;
use App\Support\Catalog\ThreadedFittingCatalog;
use App\Support\Catalog\PumpCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class CatalogController extends Controller
{
    private const FEATURED_FIREPLACES = [
        'pech-kamin-ecokamin-bavariya-optima',
        'pech-otopitelnaya-termokraft-ognivo-2k',
        'pech-kamin-ecokamin-bavariya-uglovaya',
        'pech-kamin-ecokamin-bavariya-prizmatik-pristenno-uglovoy',
    ];

    private const PELLET_POWER_RANGES = [
        'up-to-25' => ['label' => 'до 25 кВт', 'min' => null, 'max' => 25],
        '26-50' => ['label' => '26–50 кВт', 'min' => 25, 'max' => 50],
        '51-100' => ['label' => '51–100 кВт', 'min' => 50, 'max' => 100],
        'over-100' => ['label' => 'свыше 100 кВт', 'min' => 100, 'max' => null],
    ];

    public function boilerLanding(string $category, string $selection)
    {
        $landing = BoilerCatalog::LANDINGS[$category] ?? null;
        abort_unless($landing && $landing['slug'] === $selection, 404);

        return $this->show($category, $landing);
    }

    public function waterHeaterLanding(string $selection)
    {
        $landing = WaterHeaterCatalog::LANDINGS[$selection] ?? null;
        abort_unless($landing, 404);

        return $this->show('electric', ['slug' => $selection, ...$landing]);
    }

    public function threadedFittingLanding(string $selection)
    {
        $landing = ThreadedFittingCatalog::landing($selection);
        abort_unless($landing, 404);

        return $this->show(ThreadedFittingCatalog::ROOT, $landing);
    }

    public function show(string $categorySlug, ?array $specificationLanding = null)
    {
        if ($categorySlug === 'gas' && Category::active()->where('slug', WaterHeaterCatalog::GAS)->exists()) {
            return redirect()->to(url('/'.WaterHeaterCatalog::GAS).(request()->getQueryString() ? '?'.request()->getQueryString() : ''), 301);
        }

        if (request('brand')) {
            request()->merge(['brand' => Brand::canonicalId((int) request('brand'))]);
        }
        $selectedBrandId = request('brand') ? (int) request('brand') : null;

        $category = Category::where('slug', $categorySlug)
            ->where('is_active', true)
            ->with('parent')
            ->first();

        // Для "Для дачи" показываем все товары из ветки "Печи"
        if (! $category) {
            $product = Product::where('slug', $categorySlug)
                ->where(fn ($q) => $q->where('is_active', true)->orWhere('is_archived', true))
                ->with('category')
                ->first();

            if ($product && $product->category) {
                request()->attributes->set('allow_single_slug_product', true);

                return app(ProductController::class)->show($product->category->slug, $product->slug);
            }

            abort(404);
        }

        $isSaunaStoveCatalog = in_array($category->slug, SaunaStoveFilterNormalizer::CATEGORIES, true);
        $saunaPickerSlug = $isSaunaStoveCatalog ? $category->slug : null;
        // Existing volume-picker bookmarks lead to the filtered wood-stove catalogue.
        if ($category->slug === 'pechi-dlya-bani') {
            $saunaPickerSlug = Category::active()->whereIn('slug', SaunaStoveFilterNormalizer::WOOD_CATEGORIES)
                ->pluck('slug')
                ->sortBy(fn (string $slug) => array_search($slug, SaunaStoveFilterNormalizer::WOOD_CATEGORIES, true))
                ->first();
            if ($saunaPickerSlug !== null && request()->query('sauna_volume') !== null) {
                $params = http_build_query(request()->only('sauna_volume', 'in_stock'));

                return redirect(url('/'.$saunaPickerSlug).'?'.$params.'#catalog-products');
            }
        }

        if ($category->slug === 'dlya-dachi') {
            $pechki = Category::where('slug', 'pechki')->first();
            if ($pechki) {
                $allCategoryIds = $this->collectCategoryAndDescendantIds($pechki->id);
            } else {
                $allCategoryIds = $this->collectCategoryAndDescendantIds($category->id);
            }
        } else {
            $allCategoryIds = $this->collectCategoryAndDescendantIds($category->id);
        }

        $isBoilerHub = $category->slug === 'kotly';
        $isHeatPumpHub = $category->slug === HeatPumpProductPresenter::ROOT;
        $isWaterHeaterHub = $category->slug === WaterHeaterCatalog::ROOT;
        $heaterName = WaterHeaterCatalog::name($category->slug);
        $roomHeaterName = HeaterCatalog::NAMES[$category->slug] ?? null;
        $radiatorName = RadiatorCatalog::NAMES[$category->slug] ?? null;
        $pumpName = in_array($category->slug, PumpCatalog::PICKER_CATEGORIES, true) ? PumpCatalog::NAMES[$category->slug] : null;
        $manufacturerPump = in_array($category->slug, PumpCatalog::MANUFACTURER_CATEGORIES, true);
        if ($manufacturerPump && request()->has('attr')) {
            $params = request()->except('attr', 'page');
            return redirect(url()->current().($params ? '?'.http_build_query($params) : '').'#pump-picker');
        }
        $pumpHead = $pumpName !== null ? PumpCatalog::bound(request('pump_head'), 2000) : null;
        $pumpFlow = $pumpName !== null ? PumpCatalog::bound(request('pump_flow'), 10000) : null;
        $pumpHeadTo = $pumpName !== null ? PumpCatalog::bound(request('pump_head_to'), 2000) : null;
        $pumpFlowTo = $pumpName !== null ? PumpCatalog::bound(request('pump_flow_to'), 10000) : null;
        $fittingName = $category->slug === ThreadedFittingCatalog::ROOT ? 'Резьбовые фитинги' : null;
        $isRoomHeaterCatalog = $roomHeaterName !== null;
        $roomArea = $isRoomHeaterCatalog ? HeaterCatalog::roomArea(request()->query('room_area')) : null;
        $roomAreaInvalid = $isRoomHeaterCatalog && request()->has('room_area') && request('room_area') !== '' && $roomArea === null;
        $specificationName = $specificationLanding['title'] ?? BoilerCatalog::NAMES[$category->slug] ?? $heaterName ?? $roomHeaterName ?? $radiatorName ?? $fittingName ?? $pumpName;
        $specificationSearch = CatalogSearch::term(request()->query('q'));
        $scopeCatalogSearch = $fittingName !== null
            ? fn ($query) => app(ThreadedFittingCatalog::class)->search($query, $specificationSearch)
            : fn ($query) => CatalogSearch::apply($query, $specificationSearch);
        $specificationCatalog = match (true) {
            $pumpName !== null => app(PumpCatalog::class),
            $fittingName !== null => app(ThreadedFittingCatalog::class),
            $radiatorName !== null => app(RadiatorCatalog::class),
            $roomHeaterName !== null => app(HeaterCatalog::class),
            $heaterName !== null => app(WaterHeaterCatalog::class),
            $specificationName !== null => app(BoilerCatalog::class),
            default => null,
        };
        $specificationParameter = $pumpName !== null ? 'pump' : ($fittingName !== null ? 'fitting' : ($radiatorName !== null ? 'radiator' : ($roomHeaterName !== null ? 'heating' : ($heaterName !== null ? 'heater' : 'boiler'))));
        if ($category->slug === WaterHeaterCatalog::GAS && ($gasId = Category::active()->where('slug', 'gas')->value('id'))) {
            $allCategoryIds = $allCategoryIds->merge($this->collectCategoryAndDescendantIds($gasId))->unique()->values();
        }

        $boilerTypes = $isBoilerHub ? collect(config('navigation.boiler_types')) : collect();
        $subcategorySlug = request('subcategory');
        if ($isWaterHeaterHub && is_string($subcategorySlug) && in_array($subcategorySlug, [
            ...array_keys(WaterHeaterCatalog::TYPES), 'gas', WaterHeaterCatalog::BUFFER, WaterHeaterCatalog::PARTS,
        ], true)) {
            $destination = $subcategorySlug === 'gas' && Category::active()->where('slug', WaterHeaterCatalog::GAS)->exists()
                ? WaterHeaterCatalog::GAS : $subcategorySlug;
            if (Category::active()->where('slug', $destination)->exists()) {
                $query = http_build_query(request()->except('subcategory'));

                return redirect(url('/'.$destination).($query === '' ? '' : '?'.$query), 301);
            }
        }

        if ($isBoilerHub && is_string($subcategorySlug)
            && in_array($subcategorySlug, config('navigation.former_boiler_subcategories'), true)
            && Category::query()->where('slug', $subcategorySlug)->where('is_active', true)->exists()) {
            $query = http_build_query(request()->except('subcategory'));

            return redirect(url('/'.$subcategorySlug).($query === '' ? '' : '?'.$query), 301);
        }

        // Подкатегории для фильтра
        $subcategories = Category::where('parent_id', $category->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->orderBy('sort_order')
            ->get();
        $subcategoryIds = $subcategories->mapWithKeys(fn ($subcategory) => [
            $subcategory->id => $this->collectCategoryAndDescendantIds($subcategory->id),
        ]);
        $countCategoryIds = $subcategoryIds->flatten()->unique()->sort()->values();
        $subcategoryBrand = $isBoilerHub || $isWaterHeaterHub ? null : $selectedBrandId;
        $subcategoryCountsQuery = fn () => Product::query()
            ->orderable()
            ->whereIn('category_id', $countCategoryIds)
            ->when($subcategoryBrand, fn ($query) => $query->where('brand_id', $subcategoryBrand))
            ->select('category_id')
            ->selectRaw('count(*) as product_count')
            ->groupBy('category_id')
            ->toBase()
            ->pluck('product_count', 'category_id');
        $subcategoryCounts = match (true) {
            $countCategoryIds->isEmpty() => collect(),
            (bool) $subcategoryBrand => $subcategoryCountsQuery(),
            default => $this->rememberCatalogCounts('subcategories', [$countCategoryIds->all()], $subcategoryCountsQuery),
        };
        $subcategories = $subcategories
            ->each(function ($subcategory) use ($subcategoryIds, $subcategoryCounts) {
                $subcategory->products_count = $subcategoryIds[$subcategory->id]
                    ->sum(fn ($id) => (int) $subcategoryCounts->get($id, 0));
            })
            ->filter(fn ($subcategory) => $subcategory->products_count > 0)
            ->values();

        // Offer the detailed multistage picker directly from the pump hub, while
        // retaining its existing industrial category and product URLs.
        $pumpTaskCategories = $subcategories;
        if ($category->slug === PumpCatalog::ROOT) {
            $multistage = Category::active()->whereIn('id', $allCategoryIds)
                ->where('slug', 'mnogostupenchatye-nasosy')->first();
            if ($multistage) {
                $multistage->products_count = $this->collectCategoryAndDescendantIds($multistage->id)
                    ->sum(fn ($id) => (int) $subcategoryCounts->get($id, 0));
                if ($multistage->products_count > 0) $pumpTaskCategories = $subcategories->concat([$multistage]);
            }
        }

        $boilerCategories = $boilerTypes->keys()
            ->map(fn (string $slug) => $subcategories->firstWhere('slug', $slug))
            ->filter();

        $activeCategoryIds = $isBoilerHub
            ? $boilerCategories->flatMap(fn (Category $boiler) => $this->collectCategoryAndDescendantIds($boiler->id))->unique()->values()
            : $allCategoryIds;
        $waterHeaterNavigation = [];
        $waterHeaterRelated = collect();
        if ($isWaterHeaterHub) {
            $waterHeaterSlugs = [...array_keys(WaterHeaterCatalog::TYPES), 'gas'];
            $waterHeaterCategories = Category::active()->whereIn('slug', $waterHeaterSlugs)->get()->keyBy('slug');
            $activeCategoryIds = collect([$category->id])->merge($waterHeaterCategories
                ->flatMap(fn (Category $heater) => $this->collectCategoryAndDescendantIds($heater->id)))->unique()->values();
            foreach (WaterHeaterCatalog::TYPES as $slug => $type) {
                $count = $subcategories->firstWhere('slug', $slug)?->products_count ?? 0;
                if ($slug === WaterHeaterCatalog::GAS) {
                    $count += $subcategories->firstWhere('slug', 'gas')?->products_count ?? 0;
                    if (! $waterHeaterCategories->has($slug)) {
                        $slug = 'gas';
                    }
                }
                if ($count > 0) {
                    $waterHeaterNavigation[$slug] = [...$type, 'count' => $count];
                }
            }
            $waterHeaterRelated = $subcategories->whereIn('slug', [WaterHeaterCatalog::BUFFER, WaterHeaterCatalog::PARTS])->values();
        }
        $selectedSubcategory = null;
        if (is_string($subcategorySlug) && $subcategorySlug !== '') {
            $sub = Category::where('slug', $subcategorySlug)
                ->where('is_active', true)
                ->first();

            if ($sub && $sub->id !== $category->id && ($isWaterHeaterHub ? $activeCategoryIds : $allCategoryIds)->contains($sub->id)) {
                $selectedSubcategory = $sub;
                $activeCategoryIds = $this->collectCategoryAndDescendantIds($sub->id);
            }
        }

        if ($isHeatPumpHub && $selectedSubcategory === null) {
            $heatPumpParts = $subcategories->firstWhere('slug', HeatPumpProductPresenter::PARTS);
            if ($heatPumpParts) {
                $activeCategoryIds = $activeCategoryIds->diff($this->collectCategoryAndDescendantIds($heatPumpParts->id))->values();
            }
        }

        if ($category->slug === 'obogrevateli' && $selectedSubcategory === null) {
            $heaterPartsId = Category::active()->where('slug', 'komplektuyushchie-dlya-obogrevateley')->value('id');
            if ($heaterPartsId) {
                $activeCategoryIds = $activeCategoryIds->diff($this->collectCategoryAndDescendantIds((int) $heaterPartsId))->values();
                $allCategoryIds = $activeCategoryIds;
            }
        }

        if ($category->slug === 'radiatory' && $selectedSubcategory === null) {
            $partsId = Category::active()->where('slug', 'radiatornaya-armatura')->value('id');
            if ($partsId) {
                $activeCategoryIds = $activeCategoryIds->diff($this->collectCategoryAndDescendantIds((int) $partsId))->values();
                $allCategoryIds = $activeCategoryIds;
            }
        }

        $showElectricFireplaceNavigation = in_array($category->slug, ['elektrokamini', 'oblicovki'], true);
        $fireplaceType = ElectricFireplaceNavigation::selection($category->slug, request()->query('fireplace_type'));
        $fireplaceSelectionIds = $fireplaceType === null ? null
            : ElectricFireplaceNavigation::productIds($activeCategoryIds, $fireplaceType);
        $scopeFireplaceType = fn ($query) => $query->whereIntegerInRaw('products.id', $fireplaceSelectionIds);

        // Бренды с количеством товаров в категории
        $brands = Brand::whereHas('products', fn ($q) => $q->orderable()->whereIn('category_id', $activeCategoryIds)->when($fireplaceSelectionIds !== null, $scopeFireplaceType)->when($specificationSearch !== '', $scopeCatalogSearch)
        )
            ->withCount(['products' => fn ($q) => $q->orderable()->whereIn('category_id', $activeCategoryIds)->when($fireplaceSelectionIds !== null, $scopeFireplaceType)->when($specificationSearch !== '', $scopeCatalogSearch),
            ])
            ->orderBy('name')
            ->get();

        // На родительской категории без выбранной подкатегории range-фильтры
        // (мощность, площадь) не показываем — каждая подкатегория имеет свои диапазоны,
        // их объединение в один список бессмысленно для пользователя.
        $isParentView = $subcategories->isNotEmpty() && ! request('subcategory');
        // «Размер картриджа» belongs to «Фильтры» alone: on «Краны и запорная арматура» it only adds noise.
        $rangeFilterNames = ['мощность', 'обогреваемая площадь', 'площадь обогрева', 'размер картриджа'];

        // Атрибуты для фильтрации — дедупликация по имени
        // Одинаковые атрибуты (напр. "Мощность") могут быть привязаны к разным подкатегориям,
        // поэтому группируем по name и объединяем опции.
        // Также включаем атрибуты родительских категорий — они наследуются подкатегориями.
        // (Например, Толщина металла привязана к /dymohody, но нужна и на /shibery-dymohod)
        // Атрибуты с 0 товаров автоматически отфильтруются ниже.
        $ancestorCategoryIds = collect();
        $curr = $category;
        while ($curr && $curr->parent_id) {
            $ancestorCategoryIds->push($curr->parent_id);
            $curr = Category::find($curr->parent_id);
        }
        $attrCategoryIds = $activeCategoryIds->merge($ancestorCategoryIds)->unique();
        // Any level under «Дымоходы» (Моно → Трубы Моно too): calculator banner and chimney quick filters.
        $isChimneySection = $category->slug === 'dymohody'
            || Category::query()->whereIn('id', $ancestorCategoryIds)->where('slug', 'dymohody')->exists();

        $pelletPowerAttributeIds = collect();
        $pelletPowerRanges = collect();
        $isPelletPowerCatalog = in_array($category->slug, ['pelletnye-gorelki', 'kotly-na-pelletah'], true);
        if ($isPelletPowerCatalog && $specificationCatalog === null) {
            $pelletPowerAttributeIds = Attribute::query()
                ->where('type', 'value')
                ->whereHas('values', fn ($valueQuery) => $valueQuery
                    ->whereHas('product', fn ($productQuery) => $productQuery
                        ->orderable()
                        ->whereIn('category_id', $activeCategoryIds)
                    )
                )
                ->get(['id', 'name'])
                ->filter(fn (Attribute $attribute) => in_array(
                    $this->normalizeFilterName($attribute->name),
                    ['номинальная мощность', 'мощность номинальная', 'мощность', 'мощность, квт', 'мощность (квт)'],
                    true
                ))
                ->pluck('id')
                ->values();

            if ($pelletPowerAttributeIds->isNotEmpty()) {
                $pelletPowerRanges = collect(self::PELLET_POWER_RANGES)
                    ->map(function (array $range, string $key) use ($activeCategoryIds, $selectedBrandId, $pelletPowerAttributeIds) {
                        $countQuery = Product::query()
                            ->orderable()
                            ->whereIn('category_id', $activeCategoryIds)
                            ->when($selectedBrandId, fn ($query) => $query->where('brand_id', $selectedBrandId));

                        $this->applyPelletPowerRange($countQuery, $pelletPowerAttributeIds, $key);

                        return (object) [
                            'key' => $key,
                            'label' => $range['label'],
                            'products_count' => $countQuery->count(),
                        ];
                    })
                    ->filter(fn (object $range) => $range->products_count > 0)
                    ->values();
            }
        }

        $rawAttributes = Attribute::where('in_filter', true)
            ->where('type', 'select')
            ->whereIn('category_id', $attrCategoryIds)
            ->with(['options' => fn ($q) => $q->orderBy('sort_order')])
            ->orderBy('sort_order')
            ->get();

        $legacyHeaterAttributeIds = $roomHeaterName !== null
            ? $rawAttributes->filter(fn ($attribute) => HeaterCatalog::managed($attribute->name))->modelKeys()
            : ($radiatorName !== null ? $rawAttributes->filter(fn ($attribute) => RadiatorCatalog::managed($attribute->name))->modelKeys() : []);
        if ($legacyHeaterAttributeIds !== []) {
            $rawAttributes = $rawAttributes->reject(fn ($attribute) => in_array($attribute->id, $legacyHeaterAttributeIds, true));
        }

        // Счётчики товаров по всем опциям одним групповым запросом —
        // раньше был отдельный COUNT на каждую опцию каждого фильтра (N+1)
        $attributeIds = $rawAttributes->pluck('id')->sort()->values();
        $optionCountsQuery = fn () => ProductAttributeValue::query()
            ->whereIn('attribute_id', $attributeIds)
            ->whereNotNull('option_id')
            ->whereHas('product', fn ($q) => $q
                ->orderable()
                ->whereIn('category_id', $activeCategoryIds)
                ->when($fireplaceSelectionIds !== null, $scopeFireplaceType)
                ->when($selectedBrandId, fn ($query) => $query->where('brand_id', $selectedBrandId))
                ->when($specificationSearch !== '', $scopeCatalogSearch)
            )
            ->groupBy('attribute_id', 'option_id')
            ->selectRaw('attribute_id, option_id, count(*) as cnt')
            ->toBase()
            ->get();
        $optionCounts = match (true) {
            $attributeIds->isEmpty() => collect(),
            $fireplaceSelectionIds !== null || (bool) $selectedBrandId || $specificationSearch !== '' => $optionCountsQuery(),
            default => $this->rememberCatalogCounts('options', [
                collect($activeCategoryIds)->sort()->values()->all(),
                $attributeIds->all(),
            ], $optionCountsQuery),
        };

        $filterAttributes = $rawAttributes
            ->groupBy(fn ($attr) => $this->normalizeFilterName($attr->name))
            ->map(function ($group) use ($optionCounts) {
                /** @var Attribute $primary */
                $primary = $group->first();
                $allAttrIds = $group->pluck('id')->all();

                $mergedOptions = $group
                    ->flatMap(fn ($attr) => $attr->options)
                    ->groupBy(fn ($option) => $this->normalizeFilterName($option->name))
                    ->map(function ($options) use ($allAttrIds, $optionCounts) {
                        $primaryOption = $options->sortBy('sort_order')->first();
                        $optionIds = $options->pluck('id')->all();
                        $productsCount = (int) $optionCounts
                            ->whereIn('attribute_id', $allAttrIds)
                            ->whereIn('option_id', $optionIds)
                            ->sum('cnt');

                        if ($productsCount === 0) {
                            return null;
                        }

                        $dto = new \stdClass;
                        $dto->id = $primaryOption->id;
                        $dto->name = trim($primaryOption->name);
                        $dto->sort_order = $primaryOption->sort_order;
                        $dto->all_ids = $optionIds;
                        $dto->products_count = $productsCount;

                        return $dto;
                    })
                    ->filter()
                    ->sortBy('sort_order')
                    ->values();

                if ($mergedOptions->isEmpty()) {
                    return null;
                }

                $dto = new \stdClass;
                $dto->id = $primary->id;
                $dto->name = trim($primary->name);
                $dto->suffix = $this->visibleFilterSuffix($dto->name, $primary->suffix);
                $dto->type = $primary->type;
                $dto->options = $mergedOptions;
                $dto->all_ids = $allAttrIds;
                $dto->option_id_map = $mergedOptions->mapWithKeys(fn ($option) => [
                    $option->id => $option->all_ids,
                ])->all();

                return $dto;
            })
            ->filter()
            ->values();

        if ($brands->isNotEmpty()) {
            $filterAttributes = $filterAttributes
                ->reject(fn ($attr) => in_array($this->normalizeFilterName($attr->name), ['производитель', 'бренд'], true))
                ->values();
        }

        // Скрываем range-фильтры на родительской странице (без выбранной подкатегории)
        if ($isParentView) {
            $filterAttributes = $filterAttributes
                ->reject(fn ($attr) => in_array(
                    mb_strtolower(trim(preg_replace('/\s*\(.*\)/', '', $attr->name))),
                    $rangeFilterNames,
                    true
                ))
                ->values();
        }

        $priceRange = Product::query()
            ->orderable()
            ->whereIn('category_id', $activeCategoryIds)
            ->when($fireplaceSelectionIds !== null, $scopeFireplaceType)
            ->when($selectedBrandId, fn ($query) => $query->where('brand_id', $selectedBrandId))
            ->selectRaw('MIN(price) as min_price, MAX(price) as max_price')
            ->first();

        $priceMin = (int) floor($priceRange->min_price ?? 0);
        $priceMax = (int) ceil($priceRange->max_price ?? 10000);

        $allProductsCount = Product::query()
            ->orderable()
            ->whereIn('category_id', ($isBoilerHub || $isWaterHeaterHub || $isHeatPumpHub) ? $activeCategoryIds : $allCategoryIds)
            ->when($selectedBrandId, fn ($query) => $query->where('brand_id', $selectedBrandId))
            ->count();

        // Запрос товаров
        $query = Product::query()
            ->orderable()
            ->withSupplierChannels()
            ->whereIn('category_id', $activeCategoryIds)
            ->when($fireplaceSelectionIds !== null, $scopeFireplaceType)
            ->with(['category', 'brand']);

        $scopeCatalogSearch($query);

        // Фильтр по цене
        if (request('price_min')) {
            $query->where('price', '>=', request('price_min'));
        }
        if (request('price_max')) {
            $query->where('price', '<=', request('price_max'));
        }

        $isMinskFireplaceCatalog = $category->slug === 'pechi-kaminy'
            && request()->getHost() === config('app.base_domain', 'kotlov.by');
        $isStoveHeatingCatalog = $category->slug === 'pechki';
        $isElectricFireplaceCatalog = $category->slug === 'elektrokamini';
        $stoveCardCategories = ['pechki', 'pechi-kaminy', 'burzhuiki-pechi', 'peci-drovianye-otopitelnye'];
        $stoveAreaNormalizer = $isStoveHeatingCatalog ? app(StoveHeatingAreaNormalizer::class) : null;
        $stoveAreaAttributeIds = $stoveAreaNormalizer
            ? $rawAttributes->filter(fn (Attribute $attribute) => $stoveAreaNormalizer->isAreaKey($attribute->name))->modelKeys()
            : [];
        $inStockOnly = request('in_stock') === '1';

        // The Minsk fireplace filter uses the same confirmed status as the card.
        if ($inStockOnly && ! $isMinskFireplaceCatalog && ! $isElectricFireplaceCatalog) {
            $query->where('in_stock', true);
        }

        // Фильтр по бренду
        if (request('brand')) {
            $query->where('brand_id', request('brand'));
        }

        if ($isPelletPowerCatalog && $specificationCatalog === null && request('power')) {
            $this->applyPelletPowerRange(
                $query,
                $pelletPowerAttributeIds,
                (string) request('power')
            );
        }

        // Фильтр по атрибутам
        // request('attr') содержит id первичного атрибута → ищем по всем его дублям
        $legacyStoveAreaFilters = [];
        $chimneyFacetBase = $isChimneySection ? clone $query : null;
        $chimneyFacetFilters = [];
        if (request('attr')) {
            // Строим карту: первичный id → все id дублей (включая сам)
            $attrMap = $filterAttributes->mapWithKeys(fn ($attr) => [
                $attr->id => $attr,
            ]);

            foreach (request('attr') as $attrId => $optionIds) {
                if ($category->slug === \App\Support\Catalog\StabilizerCategoryPage::SLUG) {
                    $optionIds = array_values(array_filter((array) $optionIds, fn ($id) => (int) $id > 0));
                }
                if (in_array((int) $attrId, $legacyHeaterAttributeIds, true)) continue;
                if (! empty($optionIds)) {
                    $attr = $attrMap->get((int) $attrId);
                    $allAttrIds = $attr?->all_ids ?? [(int) $attrId];
                    $allOptionIds = collect((array) $optionIds)
                        ->flatMap(fn ($optionId) => $attr?->option_id_map[(int) $optionId] ?? [(int) $optionId])
                        ->unique()
                        ->values()
                        ->all();

                    $attributeFilter = function ($q) use ($allAttrIds, $allOptionIds) {
                        $q->whereIn('attribute_id', $allAttrIds)
                            ->whereIn('option_id', $allOptionIds);
                    };
                    if ($isChimneySection) {
                        $name = mb_strtolower(trim($attr?->name ?? ''));
                        $kind = in_array($name, ['диаметр', 'диаметр дымохода'], true) ? 'diameter'
                            : (in_array($name, ['тип металла', 'марка стали'], true) ? 'steel' : 'other');
                        $chimneyFacetFilters[] = [$kind, $attributeFilter];
                    }
                    if (in_array((int) $attrId, $stoveAreaAttributeIds, true)) {
                        $legacyStoveAreaFilters[] = $attributeFilter;
                    } else {
                        $query->whereHas('allAttributeValues', $attributeFilter);
                    }
                }
            }
        }

        $chimneyDiameterGroups = collect();
        $monoChimneyDiameterGroups = collect();
        $chimneySteelGroups = collect();
        if ($isChimneySection) {
            $filter = app(ChimneyDiameterQuickFilter::class);
            // A facet offers alternatives to its own selection, while respecting
            // thickness, stock and the selections in every other facet.
            $facetQuery = function (string $except) use ($chimneyFacetBase, $chimneyFacetFilters) {
                $facet = clone $chimneyFacetBase;
                foreach ($chimneyFacetFilters as [$kind, $condition]) {
                    if ($kind !== $except) $facet->whereHas('allAttributeValues', $condition);
                }
                return $facet;
            };
            $diameterFacet = $facetQuery('diameter');
            if (request()->filled('chimney_steel')) {
                $diameterFacet->whereIn('products.id', $filter->steelGroups($diameterFacet)->get(strtoupper((string) request('chimney_steel')), collect()));
            }
            $chimneyDiameterGroups = $filter->groups($diameterFacet);
            $monoChimneyDiameterGroups = $filter->groups($diameterFacet, mono: true);
            $steelFacet = $facetQuery('steel');
            if (request()->filled('chimney_diameter')) {
                $steelFacet->whereIn('products.id', $filter->groups($steelFacet)->get((string) request('chimney_diameter'), collect()));
            }
            if (request()->filled('mono_diameter')) {
                $steelFacet->whereIn('products.id', $filter->groups($steelFacet, mono: true)->get((string) request('mono_diameter'), collect()));
            }
            if (request()->filled('chimney_diameter')) {
                $query->whereIn('products.id', $chimneyDiameterGroups->get((string) request('chimney_diameter'), collect()));
            }
            if (request()->filled('mono_diameter')) {
                $query->whereIn('products.id', $monoChimneyDiameterGroups->get((string) request('mono_diameter'), collect()));
            }
            $chimneySteelGroups = $filter->steelGroups($steelFacet);
            if (request()->filled('chimney_steel')) {
                $query->whereIn('products.id', $chimneySteelGroups->get(strtoupper((string) request('chimney_steel')), collect()));
            }
        }

        $stoveHeatingFacts = [];
        $stoveAreaLinks = [];
        if ($isStoveHeatingCatalog) {
            $bands = [
                'under-50' => [StoveHeatingAreaNormalizer::UNDER_50, 'До 50 м²'],
                '50-to-100' => [StoveHeatingAreaNormalizer::FROM_50_TO_100, '50–100 м²'],
                'over-100' => [StoveHeatingAreaNormalizer::OVER_100, 'Более 100 м²'],
            ];
            $castingId = $subcategories->firstWhere('slug', 'pechnoe-i-kaminnoe-lite')?->id;
            $castingIds = $castingId ? $this->collectCategoryAndDescendantIds($castingId)->all() : [];
            $groups = [];
            $heatingProducts = (clone $query)->setEagerLoads([])
                ->whereIntegerNotInRaw('category_id', $castingIds)
                ->select('id', 'specs')
                ->with('attributeValues')
                ->lazyById(100);
            foreach ($heatingProducts as $product) {
                $fact = FireplaceSpecifications::heatingFact($product);
                if ($fact === null) {
                    continue;
                }

                $stoveHeatingFacts[$product->id] = $fact;
                if ($fact['is_area'] && ($range = $stoveAreaNormalizer->classify($fact['value'])) !== null) {
                    $groups[$range][] = $product->id;
                }
            }

            $selectedBand = request()->query('heating_area');
            if (! is_string($selectedBand) || ! isset($bands[$selectedBand])) {
                foreach ($legacyStoveAreaFilters as $attributeFilter) {
                    $query->whereHas('allAttributeValues', $attributeFilter);
                }
            }
            foreach ($bands as $key => [$range, $label]) {
                $ids = $groups[$range] ?? [];
                $active = $selectedBand === $key;
                if ($active) {
                    $query->whereIntegerInRaw('products.id', $ids);
                } elseif ($ids === []) {
                    continue;
                }

                $params = request()->except('page', 'heating_area');
                foreach ($stoveAreaAttributeIds as $attributeId) {
                    unset($params['attr'][$attributeId]);
                }
                if (empty($params['attr'])) {
                    unset($params['attr']);
                }
                if (! $active) {
                    $params['heating_area'] = $key;
                }

                $stoveAreaLinks[] = [
                    'url' => url()->current().($params ? '?'.http_build_query($params) : ''),
                    'label' => $label, 'prefix' => 'Площадь', 'count' => count($ids), 'active' => $active,
                ];
            }
        }

        $electricFireplaceLinks = [];
        $electricFireplaceCards = [];
        $nicheWidthMax = null;
        $hasNicheWidths = false;
        $selectedElectricMode = null;
        if ($isElectricFireplaceCatalog) {
            $electricModes = [
                'heat' => 'С обогревом',
                'no-heat' => 'Без обогрева',
                'steam' => 'С водяным паром',
            ];
            $requestedWidth = request()->query('niche_width_max');
            if (is_string($requestedWidth) && preg_match('/^[1-9]\d{0,4}$/D', $requestedWidth) && (int) $requestedWidth <= 10000) {
                $nicheWidthMax = (int) $requestedWidth;
            }
            $mode = request()->query('electric_mode');
            $mode = is_string($mode) && isset($electricModes[$mode]) ? $mode : null;
            $selectedElectricMode = $mode === null ? null : $electricModes[$mode];
            $matches = [];
            $counts = array_fill_keys(array_keys($electricModes), 0);
            $stockCount = 0;

            foreach ((clone $query)->with('attributeValues')->lazyById(100) as $product) {
                $facts = FireplaceSpecifications::electricCatalogFacts($product);
                $openingWidth = $facts['openingWidth'];
                $hasNicheWidths = $hasNicheWidths || $openingWidth !== null;
                if ($nicheWidthMax !== null && ($openingWidth === null || $openingWidth > $nicheWidthMax)) {
                    continue;
                }

                $inStock = $product->publicAvailabilityStatus() === Product::AVAILABILITY_IN_STOCK;
                $filters = [
                    'heat' => $facts['heating'] === true,
                    'no-heat' => $facts['heating'] === false,
                    'steam' => $facts['steam'],
                ];
                $matchesMode = $mode === null || $filters[$mode];
                $stockCount += (int) ($inStock && $matchesMode);
                if (! $inStockOnly || $inStock) {
                    foreach ($filters as $key => $matchesFilter) {
                        $counts[$key] += (int) $matchesFilter;
                    }
                    if ($matchesMode) {
                        $matches[] = $product->id;
                        $electricFireplaceCards[$product->id] = $facts['card'];
                    }
                }
            }

            if ($mode !== null || $inStockOnly || $nicheWidthMax !== null) {
                $query->whereIntegerInRaw('products.id', $matches);
            }

            $electricFireplaceLinks[] = $this->electricFireplaceFilterLink('in_stock', '1', 'В наличии', $inStockOnly, $stockCount);
            foreach ($electricModes as $key => $label) {
                if ($counts[$key] > 0 || $mode === $key) {
                    $electricFireplaceLinks[] = $this->electricFireplaceFilterLink('electric_mode', $key, $label, $mode === $key, $counts[$key]);
                }
            }
        }

        // Сортировка
        $isChimneyCatalog = $category->slug === 'dymohody'
            || $category->parent?->slug === 'dymohody';
        $isStoveOrFireplaceCatalog = in_array($category->slug, ['pechki', 'kaminy'], true)
            || in_array($category->parent?->slug, ['pechki', 'kaminy'], true);
        $isPipesCatalog = $category->slug === 'truby-i-fitingi'
            || $category->parent?->slug === 'truby-i-fitingi';

        $hasFeaturedFireplaces = false;
        $heatingSections = [];
        $showHeatingSections = $isStoveHeatingCatalog && ! request()->anyFilled([
            'sort', 'brand', 'subcategory', 'price_min', 'price_max', 'attr', 'q', 'page',
        ]);
        if ($category->slug === 'pechi-kaminy' && blank(request('sort'))) {
            $hasFeaturedFireplaces = $this->prioritizeStockedModels($query, self::FEATURED_FIREPLACES);
        }
        if ($isStoveHeatingCatalog && blank(request('sort')) && ! request('subcategory')) {
            $casting = $subcategories->firstWhere('slug', 'pechnoe-i-kaminnoe-lite');
            if ($casting) {
                $query->deprioritizeCategories($subcategoryIds[$casting->id]->all());
            }
        }

        $detectorFacts = $category->slug === 'signalizatory-zagazovannosti' ? [
            'PS-011.094' => 'Угарный газ (CO) и горючие газы',
            'PS-008.168' => 'Природный и сжиженный газ',
            'KOTLOV-004901' => 'Дым и угарный газ (CO)',
            'KOTLOV-004900' => 'Угарный газ (CO) и метан',
            'PS-008.160' => 'Угарный газ (CO)',
            'KOTLOV-004899' => 'Угарный газ (CO)',
        ] : [];
        if ($detectorFacts && blank(request('sort'))) {
            $cases = [];
            foreach (array_keys($detectorFacts) as $rank => $sku) {
                $cases[] = 'WHEN ? THEN '.$rank;
            }
            $query->orderByRaw('CASE products.sku '.implode(' ', $cases).' ELSE '.count($cases).' END', array_keys($detectorFacts));
        }

        // Promoted products (SpotlightProducts) open the section in the default order.
        if (blank(request('sort'))) {
            $query->prioritizeSpotlight();
        }

        // Price sorting must stay monotonic across stock provenance groups.
        // Keep consultation cards after offers with an approved retail price.
        if (in_array(request('sort'), ['price_asc', 'price_desc'], true)) {
            $query->prioritizeApprovedPrice()
                ->orderBy('price', request('sort') === 'price_desc' ? 'desc' : 'asc');
        }
        $query->prioritizeConfirmedStock();

        switch (request('sort')) {
            case 'price_asc':
            case 'price_desc':
                break;
            case 'name_asc':
                $query->orderBy('name');
                break;
            case 'rating':
                $query->orderByDesc('rating')
                    ->orderByDesc('reviews_count')
                    ->orderByDesc('popularity_score')
                    ->orderByDesc('views_count')
                    ->orderByDesc('id');
                break;
            case 'new':
                $query->orderByDesc('is_new')->orderByDesc('id');
                break;
            default:
                $priorityBrandId = match (true) {
                    $category->slug === 'teplovyie-nasosyi' => Brand::query()
                        ->where('slug', 'kotlov-ge')
                        ->value('id'),
                    $isChimneyCatalog => $brands->firstWhere('slug', 'teplov-i-suhov')?->id,
                    $isPipesCatalog => $brands->firstWhere('slug', 'varmega')?->id,
                    $category->slug === 'ventilyatory-nadduva' => $brands->firstWhere('slug', 'kotlov')?->id,
                    default => null,
                };

                $catalogStockAlreadyOrdered = false;

                if ($category->slug === 'schetchiki-gaza') {
                    $query->prioritizeConfirmedStock();
                    \App\Support\Catalog\EliconGasMeterCatalog::prioritizeCatalog($query);
                    $catalogStockAlreadyOrdered = true;
                }

                if (in_array($category->slug, ['pechki', 'pechi-kaminy'], true)) {
                    $query->orderByDesc('in_stock')
                        ->prioritizeNamePatterns([
                            '%Печь%',
                            '%печь%',
                            '%Плита на твердом топливе%',
                            '%плита на твердом топливе%',
                        ]);
                    $catalogStockAlreadyOrdered = true;
                }

                if ($category->slug === 'kotly-na-pelletah') {
                    $query->pelletBoilerCatalogOrder();
                    $catalogStockAlreadyOrdered = true;
                }

                if ($category->slug === 'kaminy' && ! request('subcategory')) {
                    $accessoryCategorySlugs = ['aksessuary-kaminy'];
                    $accessoryCategoryIds = Category::query()
                        ->whereIn('slug', $accessoryCategorySlugs)
                        ->whereIn('id', $allCategoryIds)
                        ->pluck('id')
                        ->flatMap(fn (int $categoryId) => $this->collectCategoryAndDescendantIds($categoryId))
                        ->unique()
                        ->values()
                        ->all();

                    if (! $catalogStockAlreadyOrdered) {
                        $query->orderByDesc('in_stock');
                        $catalogStockAlreadyOrdered = true;
                    }

                    $query->deprioritizeCategories($accessoryCategoryIds);
                }

                if ($category->slug === 'tverdotoplivnye') {
                    $residentialAreaOptionIds = $filterAttributes
                        ->first(fn ($attribute) => $this->normalizeFilterName($attribute->name) === 'обогреваемая площадь (m2)')
                        ?->options
                        ?->filter(fn ($option) => in_array(
                            $this->normalizeFilterName($option->name),
                            ['до 150 м²', '150–300 м²'],
                            true
                        ))
                        ->pluck('all_ids')
                        ->flatten()
                        ->unique()
                        ->values()
                        ->all() ?? [];

                    $query->prioritizeAttributeOptions($residentialAreaOptionIds);
                }

                $query->catalogDefaultOrder(
                    $priorityBrandId,
                    ! $catalogStockAlreadyOrdered && ($isChimneyCatalog
                        || $isStoveOrFireplaceCatalog
                        || $isPipesCatalog
                        || (($isBoilerHub || $isWaterHeaterHub) && $selectedSubcategory === null)
                        || in_array($category->slug, ['tverdotoplivnye', 'bufernye-emkosti', 'kosvennye'], true))
                );
        }

        if ($isMinskFireplaceCatalog && $inStockOnly) {
            $confirmedIds = (clone $query)->reorder()
                ->without(['category', 'brand'])
                ->select('id', 'is_active', 'is_archived', 'availability_status', 'requires_price_confirmation', 'manual_stock_management', 'in_stock')
                ->lazyById(100)
                ->filter(fn (Product $product) => $product->publicAvailabilityStatus() === Product::AVAILABILITY_IN_STOCK)
                ->pluck('id')
                ->all();
            $query->whereIntegerInRaw('products.id', $confirmedIds);
        }

        $specificationFacets = [];
        $specificationCards = [];
        $specificationMatchingIds = null;
        if ($specificationCatalog !== null) {
            if ($roomArea !== null) HeaterCatalog::forRoom($query, $roomArea);
            if (! $isBoilerHub) {
                if ($pumpName !== null) $specificationCatalog->applyBounds($query, $category->slug, $activeCategoryIds, $pumpHead, $pumpFlow, $pumpHeadTo, $pumpFlowTo);
                $specificationSelection = (array) request()->query($specificationParameter, []);
                if ($category->slug === 'kotly-na-pelletah' && is_string(request('power'))) {
                    $specificationSelection['power'] ??= request('power');
                }
                $specificationFacts = $specificationCatalog->facets($query, $category->slug, $activeCategoryIds, $specificationSelection, $specificationLanding['filters'] ?? []);
                $specificationFacets = $specificationFacts['facets'];
                $specificationCards = $specificationFacts['cards'];
                $specificationMatchingIds = $specificationFacts['matched'];
                if ($pumpName !== null) {
                    $pumpIds = $specificationCatalog->selectedIds($category->slug, $activeCategoryIds, $pumpHead, $pumpFlow, $specificationSelection, $pumpHeadTo, $pumpFlowTo);
                    $pumpBrandCounts = Product::query()->orderable()->whereIntegerInRaw('products.id', $pumpIds)
                        ->when($specificationSearch !== '', $scopeCatalogSearch)
                        ->selectRaw('brand_id, COUNT(*) as total')->groupBy('brand_id')->pluck('total', 'brand_id');
                    $brands = $brands->each(fn ($brand) => $brand->products_count = (int) $pumpBrandCounts->get($brand->id, 0))
                        ->filter(fn ($brand) => $brand->products_count > 0)->values();
                }
                if ($fittingName !== null) {
                    $fittingSelection = [];
                    foreach ($specificationCatalog->dimensions($category->slug) as $key => [, $options]) {
                        $value = $specificationLanding['filters'][$key] ?? $specificationSelection[$key] ?? null;
                        if (is_string($value) && isset($options[$value])) $fittingSelection[$key] = $value;
                    }
                    if ($fittingSelection !== []) {
                        $fittingIds = collect($specificationCatalog->facts($category->slug, $activeCategoryIds))
                            ->filter(function ($fact) use ($fittingSelection) {
                                foreach ($fittingSelection as $key => $value) {
                                    if (! in_array($value, $fact['options'][$key] ?? [], true)) return false;
                                }
                                return true;
                            })->keys();
                        $fittingBrandCounts = Product::query()->orderable()->whereIntegerInRaw('products.id', $fittingIds)
                            ->selectRaw('brand_id, COUNT(*) as total')->groupBy('brand_id')->pluck('total', 'brand_id');
                        $brands = $brands->each(fn ($brand) => $brand->products_count = (int) $fittingBrandCounts->get($brand->id, 0))
                            ->filter(fn ($brand) => $brand->products_count > 0)->values();
                    }
                }
            }
        }

        $rawSaunaVolume = request()->query('sauna_volume');
        $saunaVolume = is_string($rawSaunaVolume) && preg_match('/^\d{1,3}(?:[.,]\d{1,2})?$/D', $rawSaunaVolume)
            ? (float) str_replace(',', '.', $rawSaunaVolume)
            : null;
        $saunaVolume = $isSaunaStoveCatalog && $saunaVolume > 0 && $saunaVolume <= 100 ? $saunaVolume : null;
        $saunaVolumeLabels = [];
        if ($saunaVolume !== null) {
            $normalizer = app(SaunaStoveFilterNormalizer::class);
            $candidates = (clone $query)->reorder()
                ->setEagerLoads([])
                ->select('products.id', 'products.category_id', 'products.specs', 'products.short_description')
                ->with(['category:id,slug', 'allAttributeValues.attribute', 'allAttributeValues.option'])
                ->lazyById(100, 'products.id', 'id');

            foreach ($candidates as $product) {
                if (! in_array($product->category?->slug, SaunaStoveFilterNormalizer::CATEGORIES, true)) {
                    continue;
                }
                $volume = $normalizer->steamRoomVolume($product);
                if ($volume !== null && $volume['min'] !== null && $volume['min'] <= $saunaVolume && $saunaVolume <= $volume['max']) {
                    $saunaVolumeLabels[$product->id] = $normalizer->steamRoomVolumeLabel($volume);
                }
            }

            $query->whereIntegerInRaw('products.id', array_keys($saunaVolumeLabels));
        }

        $fireboxCards = [];
        $fireboxFilters = [];
        $isFireboxCatalog = $category->slug === FireboxSpecifications::CATEGORY;
        if ($isFireboxCatalog) {
            $fireboxSpecs = app(FireboxSpecifications::class);
            $rawGlass = request()->query('firebox_glass');
            $rawDoor = request()->query('firebox_door');
            $glass = is_string($rawGlass) && isset(FireboxSpecifications::GLASS[$rawGlass]) ? $rawGlass : null;
            $door = is_string($rawDoor) && isset(FireboxSpecifications::DOOR[$rawDoor]) ? $rawDoor : null;
            $glassCounts = array_fill_keys(array_keys(FireboxSpecifications::GLASS), 0);
            $doorCounts = array_fill_keys(array_keys(FireboxSpecifications::DOOR), 0);
            $matches = [];

            $candidates = (clone $query)->reorder()
                ->setEagerLoads([])
                ->select('products.id', 'products.name', 'products.specs')
                ->with(['allAttributeValues.attribute', 'allAttributeValues.option'])
                ->lazyById(100, 'products.id', 'id');

            foreach ($candidates as $product) {
                $facts = $fireboxSpecs->facts($product);
                $glassMatches = $glass === null || $glass === $facts['glass'];
                $doorMatches = $door === null || in_array($door, $facts['doors'], true);

                if ($doorMatches && $facts['glass'] !== null) {
                    $glassCounts[$facts['glass']]++;
                }
                if ($glassMatches) {
                    foreach ($facts['doors'] as $knownDoor) {
                        $doorCounts[$knownDoor]++;
                    }
                }
                if ($glassMatches && $doorMatches) {
                    $matches[] = $product->id;
                    $fireboxCards[$product->id] = $facts['card'];
                }
            }

            if ($glass !== null || $door !== null) {
                $query->whereIntegerInRaw('products.id', $matches);
            }
            $fireboxFilters = [
                'firebox_glass' => ['label' => 'Форма стекла', 'options' => FireboxSpecifications::GLASS, 'counts' => $glassCounts, 'selected' => $glass],
                'firebox_door' => ['label' => 'Открывание дверцы', 'options' => FireboxSpecifications::DOOR, 'counts' => $doorCounts, 'selected' => $door],
            ];
        }

        if ($showHeatingSections) {
            $groups = [
                'Отопительные печи для дачи' => [
                    ['burzhuiki-pechi', 'peci-drovianye-otopitelnye'],
                    ['pech-otopitelnaya-tsar-pechi-potapyich', 'pech-otopitelnaya-avoska-tmf'],
                ],
                'Печи-камины' => [['pechi-kaminy'], [self::FEATURED_FIREPLACES[1], self::FEATURED_FIREPLACES[0]]],
            ];
            foreach ($groups as $title => [$slugs, $preferred]) {
                $ids = Category::active()->whereIn('slug', $slugs)->pluck('id')
                    ->flatMap(fn ($id) => $this->collectCategoryAndDescendantIds($id));
                $models = (clone $query)->reorder()->whereIntegerInRaw('category_id', $ids)
                    ->where('price', '>', 0)->where('requires_price_confirmation', false);
                $this->prioritizeStockedModels($models, $preferred);
                $heatingSections[$title] = $models->prioritizeConfirmedStock()->orderBy('id')->lazy(24)
                    ->filter(fn (Product $p) => $p->hasVerifiedPublicPrice() && $p->publicAvailabilityStatus() === Product::AVAILABILITY_IN_STOCK)
                    ->take(2)->collect();
            }
        }
        $bufferSections = [];
        if ($category->slug === WaterHeaterCatalog::BUFFER && $specificationLanding === null
            && ! request()->anyFilled(['brand', 'subcategory', 'heater', 'attr', 'price_min', 'price_max', 'in_stock', 'sort', 'q', 'page'])) {
            $groups = [
                'Буферные ёмкости на 500 л' => [
                    'galmet-bufor-sg-500',
                    'bufernaia-emkost-aquastic-aq-pt-500-erp',
                    'bufernaya-emkost-s-tank-et-500',
                ],
                'Буферные ёмкости на 300 л' => ['bufernaia-emkost-galmet-bufor-sgb-300-skay-fl-seryi-70-300000'],
            ];
            $offers = (clone $query)->reorder()->whereIn('products.slug', array_merge(...array_values($groups)))
                ->get()->keyBy('slug');
            foreach ($groups as $title => $slugs) {
                $selected = collect($slugs)->map(fn (string $slug) => $offers->get($slug))->filter();
                if ($selected->isNotEmpty()) {
                    $bufferSections[$title] = $selected;
                }
            }
        }

        $saunaSections = [];
        if ($category->slug === 'pechi-dlya-bani' && ! request()->anyFilled(['subcategory', 'page', 'brand', 'attr', 'price_min', 'price_max', 'sort', 'q'])) {
            foreach (['Дровяные печи' => SaunaStoveFilterNormalizer::WOOD_CATEGORIES, 'Электрокаменки' => ['elektrokamenki']] as $title => $slugs) {
                $ids = $subcategories->whereIn('slug', $slugs)->flatMap(fn (Category $child) => $subcategoryIds[$child->id]);
                $offers = (clone $query)->whereIntegerInRaw('category_id', $ids)->limit(8)->get();
                $saunaSections[$title] = $offers->sortByDesc(fn (Product $offer) => $offer->hasVerifiedPublicPrice())->take(2);
            }
        }

        $kitSkus = array_keys(\App\Services\Suppliers\SakovichPelletKits::OPTIONS);
        $sakovichKits = $category->slug === 'kotly-na-pelletah' && request()->integer('page', 1) === 1
            ? (clone $query)->reorder()->whereIn('products.sku', $kitSkus)->get()
                ->sortBy(fn (Product $kit) => array_search($kit->sku, $kitSkus, true))
            : collect();

        $products = $query->paginate(24)->withQueryString()->fragment('catalog-products');
        $totalCount = $products->total();
        if ($isMinskFireplaceCatalog && $products->onFirstPage() && ! $hasFeaturedFireplaces
            && ! request()->anyFilled(['sort', 'brand', 'subcategory', 'price_min', 'price_max', 'attr'])) {
            $pageProducts = $products->getCollection();
            $branded = $pageProducts->filter(fn (Product $product) => $product->brand_id !== null);
            $available = $branded->filter(fn (Product $product) => $product->publicAvailabilityStatus() === Product::AVAILABILITY_IN_STOCK);
            $orderable = $inStockOnly ? collect() : $branded->diff($available)->filter(
                fn (Product $product) => $product->publicAvailabilityStatus() === Product::AVAILABILITY_CHECK
                    && $product->hasVerifiedPublicPrice()
            );
            $firstRow = $available->concat($orderable)->unique('brand_id')->take(4);
            $products->setCollection($firstRow->concat($pageProducts->diff($firstRow)));
        }

        if ($isBoilerHub) {
            $specifications = app(BoilerSpecifications::class);
            foreach ($products->getCollection()->load('allAttributeValues.attribute', 'allAttributeValues.option') as $product) {
                $slug = $product->category?->slug;
                if ($slug !== 'kotly' && isset(BoilerCatalog::NAMES[$slug])) {
                    $specificationCards[$product->id] = $specifications->catalogFacts($product, $slug, $specifications->dimensions($slug))['card'];
                }
            }
        }

        $fireplaceSpecsByProduct = $electricFireplaceCards + $specificationCards + $fireboxCards;
        if ($isSaunaStoveCatalog) {
            $normalizer = app(SaunaStoveFilterNormalizer::class);
            $stoves = $products->getCollection()->filter(
                fn (Product $product) => in_array($product->category?->slug, SaunaStoveFilterNormalizer::CATEGORIES, true)
            );
            if ($saunaVolume === null) {
                foreach ($stoves->load('allAttributeValues.attribute', 'allAttributeValues.option') as $product) {
                    if ($volume = $normalizer->steamRoomVolume($product)) {
                        $saunaVolumeLabels[$product->id] = $normalizer->steamRoomVolumeLabel($volume);
                    }
                }
            }
            foreach ($stoves as $product) {
                if (isset($saunaVolumeLabels[$product->id])) {
                    $fireplaceSpecsByProduct[$product->id]['Объём парной'] = $saunaVolumeLabels[$product->id];
                }
            }
        }
        if (in_array($category->slug, HeatPumpProductPresenter::PUMP_CATEGORIES, true)) {
            $presenter = app(HeatPumpProductPresenter::class);
            $pumps = $products->getCollection()->filter(
                fn (Product $product) => in_array($product->category?->slug, HeatPumpProductPresenter::PUMP_CATEGORIES, true)
            );
            foreach ($pumps->load('allAttributeValues.attribute', 'allAttributeValues.option') as $product) {
                $fireplaceSpecsByProduct[$product->id] = $presenter->catalogSpecs($product);
            }
        }

        if (in_array($category->slug, [...$stoveCardCategories, 'dlya-dachi'], true)) {
            $stoveProducts = $products->getCollection()->filter(
                fn (Product $product) => in_array($product->category?->slug, $stoveCardCategories, true)
            );
            foreach ($stoveProducts->load('attributeValues') as $product) {
                $fireplaceSpecsByProduct[$product->id] = FireplaceSpecifications::catalogCard($product);
            }
        }

        // Город с поддомена (через middleware CitySubdomain)
        $sharedCityIn = view()->shared('cityIn');
        $cityIn = $sharedCityIn ?: 'в Беларуси';
        $citySuffix = ' '.$cityIn;

        // Подставляем город в мета-теги из БД или генерируем автоматически
        // name_in уже содержит предлог «в» (напр. «в Борисове»)
        // Поэтому «в %city%» → cityIn, а одиночный %city% → только название (без «в»)
        $seo = app(SeoMetadataBuilder::class);
        $replaceCityIn = fn (?string $text): ?string => $seo->replaceCity($text, $cityIn);

        $category->name = $replaceCityIn($category->name) ?? $category->name;
        $category->h1 = $replaceCityIn($category->h1) ?? $category->h1;
        $category->description = $replaceCityIn($category->description) ?? $category->description;
        if ($category->content) {
            $contentCityName = preg_replace('/^в\s+/ui', '', $cityIn) ?: $cityIn;
            $category->content = str_replace(
                ['в %city%', '%city%'],
                [$cityIn, $contentCityName],
                $category->content
            );
            if (mb_strtolower($cityIn) !== 'в минске') {
                $category->content = preg_replace('/\bв\s+Минске\b/ui', $cityIn, $category->content) ?: $category->content;
            }
        }

        $currentCity = view()->shared('currentCity');
        $minskFireplaceOfficeAddress = $isMinskFireplaceCatalog
            ? app(CityContactResolver::class)->contactForCity($currentCity)['address']
            : null;
        $isCityStorefront = $currentCity?->exists && $currentCity->slug !== 'minsk';
        if ($isCityStorefront) {
            $cityCase = preg_replace('/^в\s+/ui', '', $cityIn) ?: $currentCity->name;
            $heading = trim((string) ($category->h1 ?: $category->name));
            if (mb_stripos($heading, $cityCase) === false) {
                $category->h1 = $heading.' '.$cityIn;
            }
        }

        // Local SEO written for this city in the admin (Каталог → SEO городов) wins over the shared template.
        $citySeo = $isCityStorefront ? \App\Models\CityCategorySeo::for($currentCity, $category) : null;
        if (filled($citySeo?->h1)) {
            $category->h1 = $replaceCityIn($citySeo->h1);
        }

        $name = $category->name;
        $nameLower = mb_strtolower($name);

        // Title: если старый > 70 символов — заменяем на короткий автошаблон
        $title = $seo->categoryTitle(
            $category->slug,
            $name,
            $cityIn,
            $category->meta_title,
        );

        // Description: если > 180 символов — заменяем на короткий автошаблон
        $rawDesc = $replaceCityIn($category->meta_description);
        if ($isCityStorefront) {
            $cityCase = preg_replace('/^в\s+/ui', '', $cityIn) ?: $currentCity->name;
            if ($rawDesc && mb_stripos($rawDesc, $cityCase) === false) {
                $rawDesc = null;
            }
        }
        $autoDescription = 'Купить '.$nameLower.' '.$cityIn
                .'. Каталог '.$allProductsCount.' товаров.'
                .' Доставка по Беларуси, гарантия, монтаж.';
        $description = $seo->description(
            $rawDesc && mb_strlen($rawDesc) <= SeoMetadataBuilder::DESCRIPTION_LIMIT ? $rawDesc : null,
            $autoDescription
        );

        $citySeoContent = filled($citySeo?->content) ? $replaceCityIn($citySeo->content) : null;

        if ($isHeatPumpHub && $selectedSubcategory === null) {
            $description = 'Тепловые насосы для дома и бассейна. Сравните мощность, SCOP, температуру подачи и цены. Запросите подбор по теплопотерям дома.';
        }

        if ($isMinskFireplaceCatalog) {
            $description = 'Печи-камины из стали и чугуна для дома и дачи. Сравните мощность, площадь обогрева и цены. Проверьте наличие и подберите дымоход.';
        }

        $keywords = $replaceCityIn($category->meta_keywords)
            ?: ($name.', купить '.$nameLower.' '.$cityIn.', цена, каталог');

        $canonicalBase = $category->slug === 'schetchiki-gaza'
            ? 'https://'.config('app.base_domain', 'kotlov.by')
            : 'https://'.request()->getHost();
        $categoryUrl = $canonicalBase.'/'.$category->slug;
        $specificationHeading = null;
        $robots = null;
        if ($specificationName !== null) {
            $specificationCity = request()->getHost() === config('app.base_domain', 'kotlov.by') ? 'в Минске' : $cityIn;
            $headingName = $category->slug === WaterHeaterCatalog::BUFFER && $specificationLanding === null
                ? 'Буферные ёмкости для отопления' : $specificationName;
            $specificationHeading = $headingName.' '.$specificationCity;
            $title = $specificationLanding === null
                ? $seo->categoryTitle($category->slug, $specificationName, $specificationCity, null)
                : $seo->title(null, $specificationName.' — купить '.$specificationCity.' | KOTLOV');
            $boilerDescription = match ($category->slug) {
                PumpCatalog::ROOT => 'Выберите насос по задаче: отопление, скважина, водоснабжение дома или откачка воды. Сравните напор, расход, питание и наличие.',
                ThreadedFittingCatalog::ROOT => $specificationLanding['description'] ?? 'Латунные, чугунные и стальные резьбовые фитинги. Выберите материал, размер резьбы и тип соединения, сравните цены и наличие.',
                'gazovye' => 'Настенные и напольные газовые котлы для отопления и горячей воды. Сравните контуры, мощность и камеру сгорания.',
                'elektricheskie' => 'Электрокотлы для дома. Сравните модели по мощности, площади отопления и подключению к сети 220 или 380 В.',
                'tverdotoplivnye' => 'Котлы на дровах и угле для отопления дома. Сравните мощность, площадь обогрева и материал топки.',
                'kotly-na-pelletah' => 'Пеллетные котлы с автоматической подачей топлива. Подбор по мощности и площади обогрева.',
                WaterHeaterCatalog::ROOT => 'Электрические и газовые водонагреватели, косвенные и комбинированные бойлеры. Сравните характеристики, цены и наличие.',
                'electric' => 'Накопительные и проточные модели. Подберите электрический водонагреватель по объёму, производительности и способу установки.',
                WaterHeaterCatalog::GAS, 'gas' => 'Газовые колонки для горячего водоснабжения. Сравните производительность, тип розжига и камеру сгорания.',
                'kosvennye' => 'Бойлеры для нагрева воды от системы отопления. Сравните объём, материал бака и монтаж.',
                'kombinirovannye' => 'Комбинированные бойлеры для горячего водоснабжения. Сравните объём, установку и число теплообменников.',
                WaterHeaterCatalog::BUFFER => 'Теплоаккумуляторы для систем отопления. Подбор буферной ёмкости по объёму и числу теплообменников.',
                default => 'Газовые, электрические, твердотопливные и пеллетные котлы. Сравните характеристики, цены и наличие.',
            };
            if ($roomHeaterName !== null) {
                $boilerDescription = 'Сравните подтверждённые мощность, площадь обогрева и тип установки. Площадь указана по данным производителя и зависит от условий помещения.';
            }
            if ($pumpName !== null) $boilerDescription = 'Сравните указанные в каталоге напор, расход и питание. Отфильтруйте модели по параметрам, цене и наличию; рабочую точку проверяют по кривой производителя.';
            if ($radiatorName !== null) $boilerDescription = 'Сравните материал, подключение и размеры. Теплоотдача указана вместе с температурным напором ΔT; для подбора учитывайте теплопотери помещения.';
            $description = $seo->description(null, 'Купить '.mb_strtolower($specificationName).' '.$specificationCity.'. '.($specificationLanding['description'] ?? $boilerDescription));
            if ($specificationLanding !== null) {
                $categoryUrl .= '/'.$specificationLanding['slug'];
                abort_if($products->total() === 0 && request()->query() === [], 404);
            }
            if (request()->except('page') !== []) {
                $robots = 'noindex, follow';
            }
        }

        // Local SEO of this city (admin: Каталог → SEO городов) — on the category itself, not on its filtered landings.
        if ($citySeo !== null && ($specificationLanding ?? null) === null) {
            if (filled($citySeo->meta_title)) {
                $title = $seo->title($replaceCityIn($citySeo->meta_title), $title);
            }
            if (filled($citySeo->meta_description)) {
                $description = $seo->description($replaceCityIn($citySeo->meta_description), $description);
            }
            if (filled($citySeo->h1) && $specificationHeading !== null) {
                $specificationHeading = $replaceCityIn($citySeo->h1);
            }
        }

        if ($isSaunaStoveCatalog && request()->query('sauna_volume') !== null) {
            $robots = 'noindex, follow';
        }

        if ($isFireboxCatalog && request()->hasAny(['firebox_glass', 'firebox_door'])) {
            $robots = 'noindex, follow';
        }

        if ($products->total() === 0 && ! Product::orderable()->whereIn('category_id', $allCategoryIds)->exists()) {
            $robots = 'noindex, follow';
        }

        if (request()->hasAny(['q', 'brand', 'attr', 'price_min', 'price_max', 'in_stock', 'subcategory',
            'power', 'electric_mode', 'niche_width_max', 'fireplace_type', 'sort', 'brand_sort',
            'firebox_glass', 'firebox_door', 'sauna_volume', 'room_area', 'heating', 'boiler', 'heater', 'radiator'])) {
            $robots = 'noindex, follow';
        }

        $canonical = $categoryUrl;
        if (array_keys(request()->query()) === ['page']) {
            $page = $products->currentPage();
            abort_if($page > $products->lastPage(), 404);
            if ($page > 1) {
                $canonical .= '?page='.$page;
            }
        }

        // Schema.org BreadcrumbList
        $breadcrumbs = [
            ['@type' => 'ListItem', 'position' => 1, 'name' => 'Главная', 'item' => $canonicalBase.'/'],
        ];
        $pos = 2;
        if ($category->parent_id && $category->parent) {
            $parentSchemaName = trim((string) ($category->parent->name ?: $category->parent->slug));

            $breadcrumbs[] = [
                '@type' => 'ListItem',
                'position' => $pos++,
                'name' => $parentSchemaName,
                'item' => $canonicalBase.'/'.$category->parent->slug,
            ];
        }

        $categorySchemaName = BoilerCatalog::NAMES[$category->slug] ?? $heaterName ?? trim((string) ($category->h1 ?: $category->name ?: $category->slug));

        $breadcrumbs[] = [
            '@type' => 'ListItem',
            'position' => $pos++,
            'name' => $categorySchemaName,
            'item' => $canonicalBase.'/'.$category->slug,
        ];
        if ($specificationLanding !== null) {
            $breadcrumbs[] = [
                '@type' => 'ListItem',
                'position' => $pos,
                'name' => $specificationLanding['title'],
                'item' => $categoryUrl,
            ];
        }

        $breadcrumbSchema = [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => $breadcrumbs,
        ];

        $heatPumpArticles = collect();
        $pelletBurnerFaq = collect();
        $gasMeterFaq = collect();
        $heatFluidFaq = collect();
        $pelletComparisonProducts = collect();
        $categoryImageMetadata = true;
        $categoryPhoto = $fittingName !== null && $specificationLanding !== null
            ? app(CategoryMetadataImage::class)->forProducts($products)
            : app(CategoryMetadataImage::class)->resolve($category, $allCategoryIds->all());
        $ogImage = $categoryPhoto['url'] ?? null;
        $ogImageWidth = $categoryPhoto['width'] ?? null;
        $ogImageHeight = $categoryPhoto['height'] ?? null;
        $ogImageType = $categoryPhoto['type'] ?? null;
        $ogImageAlt = $fittingName !== null ? ($specificationLanding['title'] ?? $categorySchemaName) : $categorySchemaName;
        $collectionSchema = array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'CollectionPage',
            '@id' => $canonical.'#collection',
            'url' => $canonical,
            'name' => $categorySchemaName,
            'image' => $ogImage,
        ]);
        $schemaNodes = [$breadcrumbSchema, $collectionSchema];

        if ($category->slug === 'schetchiki-gaza') {
            $gasMeterFaq = $this->gasMeterFaqItems();

            $schemaNodes[] = [
                '@context' => 'https://schema.org',
                '@type' => 'ItemList',
                'name' => 'Газовые счетчики для квартиры и частного дома',
                'numberOfItems' => $products->count(),
                'itemListElement' => $products->values()->map(fn (Product $product, int $index) => [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $product->name,
                    'url' => 'https://kotlov.by/'.$product->category->slug.'/'.$product->slug,
                ])->all(),
            ];

            $schemaNodes[] = [
                '@context' => 'https://schema.org',
                '@type' => 'FAQPage',
                'mainEntity' => $gasMeterFaq->map(fn (array $item) => [
                    '@type' => 'Question',
                    'name' => $item['question'],
                    'acceptedAnswer' => [
                        '@type' => 'Answer',
                        'text' => $item['answer'],
                    ],
                ])->values()->all(),
            ];
        }

        if ($category->slug === 'teplonositeli') {
            $heatFluidFaq = $this->heatFluidFaqItems();

            $schemaNodes[] = [
                '@context' => 'https://schema.org',
                '@type' => 'FAQPage',
                'mainEntity' => $heatFluidFaq->map(fn (array $item) => [
                    '@type' => 'Question',
                    'name' => $item['question'],
                    'acceptedAnswer' => [
                        '@type' => 'Answer',
                        'text' => $item['answer'],
                    ],
                ])->values()->all(),
            ];
        }

        if ($category->slug === 'teplovyie-nasosyi') {
            $articleOrder = [
                'postuplenie-teplovyh-nasosov-kotlov-na-sklad',
                'kak-vybrat-teplovoy-nasos',
                'teplovye-nasosy-ge-r290-vysokotemperaturnye',
                'montazh-teplovogo-nasosa-16-kvt-r290-loshany',
                'montazh-teplovogo-nasosa-kotlov-ge-16-kvt-r290-smolevichskiy-rayon',
                'teplovoy-nasos-kotlov-ge-24-kvt-r32-nareyki',
                'teplovoy-nasos-115-kvt-r290-ostroshitskiy-gorodok',
            ];

            $heatPumpArticles = BlogPost::published()
                ->whereIn('slug', $articleOrder)
                ->get()
                ->sortBy(fn (BlogPost $post) => array_search($post->slug, $articleOrder, true))
                ->values();

            $schemaNodes[] = [
                '@context' => 'https://schema.org',
                '@type' => 'ItemList',
                'name' => $selectedSubcategory?->name ?? 'Тепловые насосы',
                'numberOfItems' => $products->count(),
                'itemListElement' => $products->values()->map(fn (Product $product, int $index) => [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $product->name,
                    'url' => 'https://kotlov.by/'.$product->category->slug.'/'.$product->slug,
                ])->all(),
            ];

            $schemaNodes[] = [
                '@context' => 'https://schema.org',
                '@type' => 'FAQPage',
                'mainEntity' => $this->heatPumpFaqSchema(),
            ];
        }

        if ($category->slug === 'pelletnye-gorelki') {
            $pelletBurnerFaq = $this->pelletBurnerFaqItems();
            $comparisonOrder = [
                'pelletnaya-gorelka-kotlov-xo-evo-18-kvt-ea140',
                'pelletnaya-gorelka-hotta-ceramik-30-kvt-komplekt-3',
                'pelletnaya-gorelka-kotlov-xo-ceramic-pro-100-kvt',
            ];
            $pelletComparisonProducts = Product::query()
                ->orderable()
                ->whereIn('slug', $comparisonOrder)
                ->with(['category', 'brand'])
                ->get()
                ->sortBy(fn (Product $product) => array_search($product->slug, $comparisonOrder, true))
                ->values();

            $schemaNodes[] = [
                '@context' => 'https://schema.org',
                '@type' => 'ItemList',
                'name' => 'Пеллетные горелки',
                'numberOfItems' => $products->count(),
                'itemListElement' => $products->values()->map(fn (Product $product, int $index) => [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $product->name,
                    'url' => 'https://kotlov.by/'.$product->category->slug.'/'.$product->slug,
                ])->all(),
            ];

            $schemaNodes[] = [
                '@context' => 'https://schema.org',
                '@type' => 'FAQPage',
                'mainEntity' => $pelletBurnerFaq->map(fn (array $item) => [
                    '@type' => 'Question',
                    'name' => $item['question'],
                    'acceptedAnswer' => [
                        '@type' => 'Answer',
                        'text' => $item['answer'],
                    ],
                ])->values()->all(),
            ];
        }

        if ($category->slug === 'kotly-na-pelletah') {
            $schemaNodes[] = [
                '@context' => 'https://schema.org',
                '@type' => 'ItemList',
                'name' => 'Пеллетные котлы',
                'numberOfItems' => $products->count(),
                'itemListElement' => $products->values()->map(fn (Product $product, int $index) => [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $product->name,
                    'url' => 'https://kotlov.by/'.$product->category->slug.'/'.$product->slug,
                ])->all(),
            ];
        }

        if ($category->slug === 'tverdotoplivnye') {
            $schemaNodes[] = [
                '@context' => 'https://schema.org',
                '@type' => 'ItemList',
                'name' => 'Твердотопливные котлы',
                'numberOfItems' => $products->count(),
                'itemListElement' => $products->values()->map(fn (Product $product, int $index) => [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $product->name,
                    'url' => 'https://kotlov.by/'.$product->category->slug.'/'.$product->slug,
                ])->all(),
            ];
        }

        if (in_array($category->slug, ['gazovye', 'elektricheskie'], true)) {
            $schemaNodes[] = [
                '@context' => 'https://schema.org',
                '@type' => 'ItemList',
                'name' => $category->slug === 'gazovye' ? 'Газовые котлы' : 'Электрические котлы',
                'numberOfItems' => $products->count(),
                'itemListElement' => $products->values()->map(fn (Product $product, int $index) => [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $product->name,
                    'url' => 'https://kotlov.by/'.$product->category->slug.'/'.$product->slug,
                ])->all(),
            ];
        }

        $stoveSchemaNames = [
            'pechki' => 'Печи для дома и дачи',
            'pechi-kaminy' => 'Печи-камины',
            'pechi' => 'Дровяные печи',
            'peci-drovianye-otopitelnye' => 'Дровяные отопительные печи',
        ];

        if (isset($stoveSchemaNames[$category->slug])) {
            $schemaNodes[] = [
                '@context' => 'https://schema.org',
                '@type' => 'ItemList',
                'name' => $stoveSchemaNames[$category->slug],
                'numberOfItems' => $products->count(),
                'itemListElement' => $products->values()->map(fn (Product $product, int $index) => [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $product->name,
                    'url' => 'https://kotlov.by/'.$product->category->slug.'/'.$product->slug,
                ])->all(),
            ];
        }

        if ($category->slug === \App\Support\Catalog\StabilizerCategoryPage::SLUG) {
            $schemaNodes[] = [
                '@context' => 'https://schema.org', '@type' => 'ItemList',
                'numberOfItems' => $products->count(),
                'itemListElement' => $products->values()->map(fn (Product $product, int $index) => [
                    '@type' => 'ListItem', 'position' => $index + 1,
                    'name' => $product->name,
                    'url' => 'https://'.request()->getHost().'/'.$product->category->slug.'/'.$product->slug,
                ])->all(),
            ];
            if (\App\Support\Catalog\StabilizerCategoryPage::showGuide()) {
                $schemaNodes[] = [
                    '@context' => 'https://schema.org', '@type' => 'FAQPage',
                    'mainEntity' => array_map(fn (array $item) => [
                        '@type' => 'Question', 'name' => $item['question'],
                        'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['answer']],
                    ], \App\Support\Catalog\StabilizerCategoryPage::faq()),
                ];
            }
        }

        $schemaJson = json_encode(
            count($schemaNodes) === 1 ? $schemaNodes[0] : $schemaNodes,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        $installerRecruitment = $this->installerRecruitmentContext($category);
        $catalogIntro = match ($category->slug) {
            \App\Support\Catalog\StabilizerCategoryPage::SLUG => \App\Support\Catalog\StabilizerCategoryPage::INTRO,
            'kotly' => $selectedSubcategory === null ? 'Выберите котёл по виду топлива. Для быстрого подбора можно показать модели в наличии.' : null,
            'elektrokamini' => 'Электрические очаги и камины для дома. Сравните диагональ, эффект пламени, мощность и площадь обогрева.',
            'tverdotoplivnye' => 'Твердотопливные котлы для отопления дома на дровах, угле и пеллетах. Подберите модель по мощности, площади обогрева и типу топлива.',
            'kotly-na-pelletah' => 'Пеллетные котлы с автоматической подачей топлива для дома и коммерческих объектов. Сравните мощность, объём бункера, автоматику и доступность сервисного обслуживания.',
            'gazovye' => 'Газовые котлы для отопления и горячего водоснабжения. Подберите одноконтурную или двухконтурную модель по мощности, способу установки и типу камеры сгорания.',
            'elektricheskie' => 'Электрические котлы для основного или резервного отопления дома. Сравните мощность, площадь обогрева, число фаз и возможности автоматики.',
            'electric' => 'Электрические накопительные и проточные водонагреватели для квартиры, дома и дачи. Сравните объём, мощность, форму бака и способ установки.',
            'vodonagrevateli' => 'Сравните водонагреватели по типу нагрева, объёму бака, производительности и способу установки.',
            'bufernye-emkosti' => 'Буферные ёмкости и теплоаккумуляторы для котлов и систем отопления. Сравните модели по объёму, конструкции и наличию теплообменника.',
            WaterHeaterCatalog::GAS, 'gas' => 'Газовые водонагреватели и колонки. Сравните расход горячей воды, тип розжига и камеру сгорания.',
            'kombinirovannye' => 'Бойлеры с несколькими источниками нагрева. Сравните объём бака, установку и теплообменники.',
            'kosvennye' => 'Бойлеры косвенного нагрева для горячего водоснабжения от котла или теплового насоса. Сравните модели по объёму, установке, материалу бака и числу теплообменников.',
            'pechki' => 'Отопительные и дровяные печи для дома и дачи. Сравните модели по мощности, площади обогрева, материалу и диаметру дымохода.',
            'pechi-kaminy' => 'Печи-камины для отопления дома с обзором пламени. Выбирайте по мощности, материалу, наличию варочной панели и подключению дымохода.',
            'pechi' => 'Дровяные печи для отопления дома, дачи и мастерской. Подберите печь по мощности, объёму помещения, материалу и диаметру дымохода.',
            'peci-drovianye-otopitelnye' => 'Дровяные отопительные печи для дома, дачи и мастерской. Сравните модели по мощности, площади обогрева, материалу и диаметру дымохода.',
            'kaminy' => 'Камины для дома: каминные топки, электрокамины, порталы и аксессуары. Сравните тип, размер, мощность и вариант монтажа.',
            'topki' => 'Каминные топки из стали и чугуна с прямым, угловым и трёхсторонним стеклом. Сравните ширину, мощность, материал и тип открывания дверцы.',
            'dymohody' => 'Дымоходы из нержавеющей стали для котлов, печей и каминов. Моно- и сэндвич-системы, крепления и фасонные элементы с подбором по диаметру.',
            'dymohody-mono' => 'Одностенные дымоходы Моно для прокладки внутри отапливаемых помещений и гильзования каналов. Сравните диаметр, марку и толщину стали.',
            'dymohody-sendvich' => 'Утеплённые сэндвич-дымоходы для наружных участков и проходов через перекрытия. Подберите систему по диаметру, толщине стали и слою изоляции.',
            'truby-i-fitingi' => 'Трубы и фитинги для систем отопления, водоснабжения и тёплого пола. Сравните материал, диаметр, тип соединения и рабочее давление.',
            'truby-iz-sshitogo-polietilena' => 'Трубы из сшитого полиэтилена для отопления и водяного тёплого пола. Подберите диаметр, толщину стенки и длину бухты.',
            'rezbovye-fitingi' => 'Резьбовые фитинги для разъёмных соединений труб: муфты, угольники, тройники и переходники. Сравните размер резьбы и материал.',
            'vodyanoy-teplyy-pol' => 'Комплектующие для водяного тёплого пола: трубы, фитинги и элементы подключения. Подберите совместимые компоненты системы.',
            'teplonositeli' => 'Теплоносители (антифризы) для систем отопления на этиленгликоле и пропиленгликоле: готовые растворы −30 и −65 °C и концентраты в канистрах 10 и 20 кг. Ниже — как выбрать основу и рассчитать нужный объём.',
            'schetchiki-gaza' => 'Газовые счетчики для квартиры и частного дома: диафрагменные и ультразвуковые модели БелОМО. Сравните типоразмер, направление потока и монтажную длину.',
            'press-fitingi' => 'Пресс-фитинги для быстрых неразъёмных соединений труб. Сравните диаметр, профиль прессования, материал и назначение.',
            'kompressionnye-fitingi' => 'Компрессионные фитинги для труб отопления и водоснабжения. Подберите тип соединения, диаметр и материал корпуса.',
            'krepleniya-dlya-trub' => 'Крепления для надёжной фиксации труб: клипсы, хомуты и опоры. Сравните диаметр, материал и способ монтажа.',
            'bani-i-sauny' => 'Печи и оборудование для бани и сауны. Подберите банную печь по объёму парной, материалу, типу каменки и выносу топки.',
            'drovyanye-pechi-dlya-bani', 'drovianye-peci-bannye' => 'Дровяные печи для бани и сауны. Сравните модели по объёму парной, материалу, типу каменки и конструкции топочного канала.',
            default => null,
        };

        $catalogSpotlight = null;
        $catalogNavigationGroups = collect();

        // A large section shows its subcategories in the groups of the mega menu.
        if (! $isWaterHeaterHub && CategoryNavigationGroups::has($category->slug)) {
            $catalogNavigationGroups = CategoryNavigationGroups::for($category->slug, $subcategories);
        }
        if ($category->slug === 'dymohody') {
            $teplovBrand = $brands->firstWhere('slug', 'teplov-i-suhov');

            if ($teplovBrand) {
                $catalogSpotlight = [
                    'eyebrow' => 'Основной ассортимент',
                    'title' => 'Дымоходы «Теплов и Сухов»',
                    'text' => 'Моно, сэндвич, переходы, ревизии и крепления одной модульной системы. Фильтр покажет весь доступный ассортимент бренда.',
                    'url' => url('/dymohody').'?brand='.$teplovBrand->id,
                    'button' => 'Все товары бренда',
                ];
            }
        }

        if ($category->slug === 'truby-i-fitingi') {
            $varmegaBrand = $brands->firstWhere('slug', 'varmega');

            if ($varmegaBrand) {
                $catalogSpotlight = [
                    'eyebrow' => 'Основной ассортимент',
                    'title' => 'Трубы и фитинги Varmega',
                    'text' => 'Пресс-фитинги, резьбовые и компрессионные соединения, трубы и комплектующие одной совместимой системы.',
                    'url' => url('/truby-i-fitingi').'?brand='.$varmegaBrand->id,
                    'button' => 'Все товары бренда',
                ];
            }
        }

        if ($category->slug === 'schetchiki-gaza') {
            $belomoBrand = $brands->firstWhere('slug', 'belomo');

            if ($belomoBrand) {
                $catalogSpotlight = [
                    'eyebrow' => 'Белорусский производитель',
                    'title' => 'Газовые счетчики БелОМО',
                    'text' => 'Бытовые диафрагменные СГД и СГМН, а также ультразвуковые СКАТ. Подберите исполнение по расходу газа, направлению потока и монтажной длине.',
                    'url' => url('/brands/belomo'),
                    'button' => 'Каталог БелОМО',
                ];
            }
        }

        if ($category->slug === 'bani-i-sauny') {
            $saunaStoves = $subcategories->firstWhere('slug', 'pechi-dlya-bani');

            if ($saunaStoves) {
                $catalogSpotlight = [
                    'eyebrow' => 'Главный раздел',
                    'title' => 'Печи для бани',
                    'text' => 'Дровяные печи и электрокаменки для парных разного объёма. Сравните цены и наличие моделей.',
                    'url' => url('/'.$saunaStoves->slug),
                    'button' => 'Смотреть банные печи',
                ];
            }
        }

        // Баннер акции ЭкоКамин в разделах каминов и топок.
        $ecokaminPromo = ! $showElectricFireplaceNavigation
            && (in_array($category->slug, ['kaminy', 'pechi-kaminy', 'topki', 'pechki'], true) || $category->parent?->slug === 'kaminy')
            ? EcokaminPromotion::showcase()
            : null;
        // Свой вариант баннера: в топках — про топки Дельта, Альфа, Вега, Primo; в печах и печах-каминах — про камины.
        $ecokaminPromoVariant = match (true) {
            ! $ecokaminPromo => 'all',
            $category->slug === 'topki' || $category->parent?->slug === 'topki' => 'delta',
            in_array($category->slug, ['pechki', 'pechi-kaminy'], true) || $category->parent?->slug === 'pechi-kaminy' => 'fireplaces',
            default => 'all',
        };
        [$hitsKey, $discountKey] = match ($ecokaminPromoVariant) {
            'delta' => ['fireboxHits', 'fireboxMaxDiscount'],
            'fireplaces' => ['fireplaceHits', 'fireplaceMaxDiscount'],
            default => ['hits', 'maxDiscount'],
        };
        $ecokaminPromoHits = $ecokaminPromo[$hitsKey] ?? collect();
        $ecokaminPromoMaxDiscount = $ecokaminPromo[$discountKey] ?? 0;

        $cityStorefrontBranch = $isCityStorefront
            ? PartnerBranch::query()->visibleIn($currentCity)->first()
            : null;

        $electricFilterChips = $this->catalogFilterChips($brands, $subcategories, $rawAttributes, $selectedElectricMode, $nicheWidthMax, $inStockOnly);

        if ($specificationSearch !== '') {
            $electricFilterChips[] = [
                'label' => 'Поиск: '.$specificationSearch,
                'url' => request()->fullUrlWithoutQuery(['q', 'page']).'#catalog-products',
            ];
        }

        if ($specificationName !== null) {
            foreach (['pump_head' => [$pumpHead, 'Макс. напор от', 'м'], 'pump_flow' => [$pumpFlow, 'Макс. расход от', 'м³/ч'], 'pump_head_to' => [$pumpHeadTo, 'Макс. напор до', 'м'], 'pump_flow_to' => [$pumpFlowTo, 'Макс. расход до', 'м³/ч']] as $parameter => [$value, $label, $unit]) {
                if ($value !== null) $electricFilterChips[] = ['label' => $label.' '.str_replace('.', ',', (string) $value).' '.$unit,
                    'url' => request()->fullUrlWithoutQuery([$parameter, 'page']).'#catalog-products'];
            }
            if ($roomArea !== null) {
                $electricFilterChips[] = [
                    'label' => 'Комната: '.str_replace('.', ',', (string) $roomArea).' м²',
                    'url' => request()->fullUrlWithoutQuery(['room_area', 'page']).'#catalog-products',
                ];
            }
            $specificationParams = request()->except('page');
            foreach ($specificationFacets as $key => &$facet) {
                foreach ($facet['options'] as $value => &$option) {
                    $params = $specificationParams;
                    if ($key === 'power' && $category->slug === 'kotly-na-pelletah') {
                        unset($params['power']);
                    }
                    $params[$specificationParameter] = (array) ($params[$specificationParameter] ?? []);
                    if ($option['active']) {
                        unset($params[$specificationParameter][$key]);
                    } else {
                        $params[$specificationParameter][$key] = $value;
                    }
                    $option['url'] = url()->current().($params ? '?'.http_build_query($params) : '').'#catalog-products';
                    if ($option['active']) {
                        $electricFilterChips[] = ['label' => $option['label'], 'url' => $option['url']];
                    }
                }
                unset($option);
            }
            unset($facet);
            $catalogIntro = $roomHeaterName !== null
                ? 'Сравните мощность, площадь обогрева и тип установки. Площадь указана производителем: результат зависит от теплоизоляции и условий помещения.'
                : ($specificationLanding['description'] ?? $catalogIntro);
        }
        if ($pumpName !== null) $catalogIntro = 'Найдите модель для замены или сузьте список по параметрам, цене и наличию.';
        $specificationCollections = match ($category->slug) {
            ThreadedFittingCatalog::ROOT => app(ThreadedFittingCatalog::class)->links($activeCategoryIds, is_string(request('fitting.type')) && isset(ThreadedFittingCatalog::TYPES[request('fitting.type')]) ? request('fitting.type') : null),
            'kotly' => [
                ['path' => '/gazovye/nastennye-dvuhkonturnye', 'short' => 'Настенные двухконтурные газовые котлы'],
                ['path' => '/tverdotoplivnye/na-drovah', 'short' => 'Твердотопливные котлы на дровах'],
            ],
            WaterHeaterCatalog::ROOT, 'electric' => [
                ['path' => '/electric/nakopitelnye', 'short' => 'Накопительные водонагреватели'],
                ['path' => '/electric/protochnye', 'short' => 'Проточные водонагреватели'],
            ],
            default => isset(BoilerCatalog::LANDINGS[$category->slug]) ? [[
                'path' => '/'.$category->slug.'/'.BoilerCatalog::LANDINGS[$category->slug]['slug'],
                'short' => BoilerCatalog::LANDINGS[$category->slug]['short'],
            ]] : [],
        };
        $replacedSpecificationAttributes = $pumpName !== null ? ['voltage' => '/напряжение|параметры электросети/u', 'length' => '/монтажная длина/u', 'diameter' => '/диаметр насоса|ø насоса/u'] : ($fittingName !== null ? ['material' => '/^материал(?: корпуса| изделия)?$/u', 'type' => '/^(?:вид фитинга|тип фитинга|тип товара)$/u'] : ($roomHeaterName !== null ? [
            'power' => '/мощност/u', 'area' => '/площад|эффективен для/u',
            'mount' => '/установ|монтаж|размещен/u',
        ] : ($heaterName !== null ? [
            'volume' => '/^(?:объем|объём)(?: (?:внутреннего )?бака)?(?:[ (,]|$)/ui',
            'kind' => '/^тип (?:нагрева|водонагревателя)$/ui',
            'flow' => '/^производительность/u',
            'chamber' => '/^(?:тип )?камер[аы] сгорания/u',
            'ignition' => '/^(?:тип )?розжиг/u',
            'exchangers' => '/^(?:число|количество) теплообменников/u',
        ] : [
            'power' => '/^мощност/u',
            'area' => '/^(?:обогреваемая площадь|площадь (?:обогрева|отопления))/u',
            'mount' => '/^(?:установка|тип установки|способ установки|монтаж)/u',
            'circuits' => '/^(?:количество контуров|контурность)/u',
            'chamber' => '/^(?:камера сгорания|тип камеры сгорания)/u',
            'fuel' => '/^(?:топливо|тип топлива|вид топлива)/u',
            'firebox' => '/^материал топки/u',
            'voltage' => '/^напряжение/u',
        ])));
        $specificationFilterAttributes = $filterAttributes;
        if ($manufacturerPump) $specificationFilterAttributes = collect();
        if ($specificationCatalog !== null && ! $isBoilerHub && ! $manufacturerPump) {
            $replaced = $roomHeaterName !== null ? $replacedSpecificationAttributes : array_intersect_key($replacedSpecificationAttributes, $specificationFacets + ($specificationLanding['filters'] ?? []));
            $specificationFilterAttributes = $filterAttributes->reject(function ($attribute) use ($replaced) {
                if (request()->filled('attr.'.$attribute->id)) {
                    return false;
                }
                foreach ($replaced as $pattern) {
                    if (preg_match($pattern, $this->normalizeFilterName($attribute->name))) {
                        return true;
                    }
                }

                return false;
            });
        }

        if ($specificationMatchingIds !== null && $specificationFilterAttributes->isNotEmpty()) {
            $matchingOptions = ProductAttributeValue::query()
                ->whereIntegerInRaw('product_id', $specificationMatchingIds)
                ->whereIntegerInRaw('attribute_id', $specificationFilterAttributes->flatMap(fn ($attr) => $attr->all_ids)->all())
                ->whereNotNull('option_id')
                ->selectRaw('option_id, count(distinct product_id) as cnt')
                ->groupBy('option_id')
                ->pluck('cnt', 'option_id');

            $specificationFilterAttributes = $specificationFilterAttributes->filter(function ($attribute) use ($matchingOptions) {
                if (request()->filled('attr.'.$attribute->id)) {
                    return true;
                }
                $attribute->options = $attribute->options->filter(function ($option) use ($matchingOptions) {
                    $option->products_count = collect($option->all_ids)->sum(fn ($id) => $matchingOptions[$id] ?? 0);

                    return $option->products_count > 0;
                });

                return $attribute->options->isNotEmpty();
            });
        }

        return view('pages.catalog', compact(
            'sakovichKits', 'saunaSections', 'heatingSections', 'bufferSections', 'detectorFacts',
            'isChimneySection',
            'ecokaminPromoHits',
            'ecokaminPromoMaxDiscount',
            'ecokaminPromoVariant',
            'category',
            'isMinskFireplaceCatalog',
            'isStoveHeatingCatalog',
            'isElectricFireplaceCatalog',
            'cityIn',
            'electricFireplaceLinks',
            'showElectricFireplaceNavigation',
            'fireplaceType',
            'electricFilterChips',
            'nicheWidthMax',
            'hasNicheWidths',
            'stoveAreaAttributeIds',
            'stoveAreaLinks',
            'stoveHeatingFacts',
            'minskFireplaceOfficeAddress',
            'fireplaceSpecsByProduct',
            'fireboxFilters',
            'isSaunaStoveCatalog',
            'saunaPickerSlug',
            'saunaVolume',
            'subcategories',
            'brands',
            'filterAttributes',
            'chimneyDiameterGroups',
            'monoChimneyDiameterGroups',
            'chimneySteelGroups',
            'products',
            'priceMin',
            'priceMax',
            'totalCount',
            'allProductsCount',
            'title',
            'description',
            'keywords',
            'canonical',
            'schemaJson', 'categoryImageMetadata', 'ogImage', 'ogImageWidth', 'ogImageHeight', 'ogImageType', 'ogImageAlt',
            'heatPumpArticles',
            'pelletBurnerFaq',
            'gasMeterFaq',
            'heatFluidFaq',
            'pelletPowerRanges',
            'pelletComparisonProducts',
            'installerRecruitment',
            'catalogIntro',
            'citySeoContent',
            'catalogSpotlight',
            'catalogNavigationGroups', 'cityStorefrontBranch', 'isCityStorefront',
            'pumpName', 'pumpHead', 'pumpFlow', 'pumpHeadTo', 'pumpFlowTo', 'pumpTaskCategories',
            'specificationHeading', 'specificationSearch', 'specificationFacets', 'specificationFilterAttributes', 'specificationLanding', 'specificationCollections', 'robots',
            'isWaterHeaterHub', 'waterHeaterNavigation', 'waterHeaterRelated', 'heaterName', 'categorySchemaName',
            'isRoomHeaterCatalog', 'roomArea', 'roomAreaInvalid',
            'isBoilerHub', 'boilerTypes', 'boilerCategories', 'selectedSubcategory', 'inStockOnly'
        ));
    }

    private function rememberCatalogCounts(string $type, array $ids, \Closure $calculate): Collection
    {
        $ttl = (int) config('shop.catalog_counts_cache_seconds');
        if ($ttl <= 0) {
            return $calculate();
        }

        // Use the file store so repeated catalog requests do not hit MySQL for these counts.
        $key = 'catalog-counts:v1:'.$type.':'.hash('sha256', json_encode($ids, JSON_THROW_ON_ERROR));

        return Cache::store('file')->remember($key, $ttl, $calculate);
    }

    private function heatFluidFaqItems(): Collection
    {
        return collect([
            [
                'question' => 'Какой теплоноситель лучше: на этиленгликоле или пропиленгликоле?',
                'answer' => 'Этиленгликоль дешевле, у него ниже вязкость и выше теплоотдача, но он токсичен — его применяют только в закрытых системах без контакта с питьевой водой. Пропиленгликоль нетоксичен: его выбирают для двухконтурных котлов, систем с бойлером косвенного нагрева, открытых систем и пищевых объектов.',
            ],
            [
                'question' => 'Что выбрать: готовый раствор −30 °C, −65 °C или концентрат?',
                'answer' => 'Готовый −30 °C заливают без разбавления — это вариант для большинства домов Беларуси. Состав −65 °C берут для домов, которые зимой остаются без отопления, либо разбавляют водой до нужной температуры. Концентрат выгоднее всего: из 10 кг получается около 20 кг теплоносителя −30 °C, но разбавлять его нужно точно по таблице производителя дистиллированной водой.',
            ],
            [
                'question' => 'Сколько теплоносителя нужно для системы отопления?',
                'answer' => 'Сложите объём котла, радиаторов, труб и около трети объёма расширительного бака. Ориентиры: секция алюминиевого радиатора — 0,2–0,45 л, стальной радиатор 500×1000 тип 22 — 5–6 л, 10 м трубы 20 мм — около 2 л. Типичная система дома 100–150 м² вмещает 80–150 л. Помните, что в канистре 20 кг около 18–19 л, и берите запас 10–15 %.',
            ],
            [
                'question' => 'Можно ли смешивать теплоносители разных марок или доливать воду?',
                'answer' => 'Смешивать разные марки и составы на разной основе не рекомендуется: пакеты присадок могут конфликтовать и выпадать в осадок. Доливать воду в готовый раствор нельзя — повысится температура замерзания. Для доливки используйте тот же теплоноситель.',
            ],
            [
                'question' => 'Подходит ли антифриз для любого котла?',
                'answer' => 'Большинство газовых, твердотопливных, ТЭНовых и индукционных котлов допускают гликолевые теплоносители, но это нужно проверить в паспорте котла: некоторые производители требуют снижать мощность или запрещают антифриз. Электродные (ионные) котлы работают только со специальными теплоносителями с подходящей электропроводностью.',
            ],
            [
                'question' => 'Как часто нужно менять теплоноситель?',
                'answer' => 'Качественный теплоноситель сохраняет свойства 5–10 лет в зависимости от состава и условий эксплуатации. Раз в сезон проверяйте цвет, прозрачность и pH: помутнение, осадок, резкий запах или pH ниже 7 — признаки того, что присадки выработаны и жидкость пора заменить.',
            ],
        ]);
    }

    private function gasMeterFaqItems(): Collection
    {
        return collect([
            [
                'question' => 'Как выбрать газовый счетчик для квартиры?',
                'answer' => 'Сверьте максимальный суммарный расход газовых приборов, направление потока, межосевое расстояние и требования проекта газоснабжения. Для одной плиты часто рассматривают G1,6 или G2,5, но окончательное исполнение должен подтвердить проектировщик или газоснабжающая организация.',
            ],
            [
                'question' => 'Чем отличаются счетчики G1,6, G2,5, G4, G6 и G10?',
                'answer' => 'Маркировка обозначает типоразмер и диапазон расхода. Чем больше суммарное потребление подключенных приборов, тем выше требуется пропускная способность. Выбирать счетчик только по названию класса нельзя — ориентируйтесь на паспортные расходы оборудования и проект.',
            ],
            [
                'question' => 'Как определить левое или правое исполнение?',
                'answer' => 'Исполнение выбирают по направлению движения газа через счетчик и расположению входного патрубка. Перед заказом сравните направление стрелки, схему подключения и монтажную длину 110, 200 или 250 мм со старым прибором или проектом.',
            ],
            [
                'question' => 'Можно ли самостоятельно заменить счетчик газа?',
                'answer' => 'Нет. Монтаж, пломбирование и ввод прибора учета выполняются в установленном порядке уполномоченной организацией. До покупки согласуйте модель и комплект документов с обслуживающей газоснабжающей организацией.',
            ],
            [
                'question' => 'Есть ли у газовых счетчиков документы для установки в Беларуси?',
                'answer' => 'Для конкретной модификации необходимо проверить паспорт, сведения о поверке и документы о соответствии. Запросите комплект документов у менеджера до оплаты: требования могут различаться по модели и объекту.',
            ],
        ]);
    }

    private function visibleFilterSuffix(string $name, ?string $suffix): ?string
    {
        $suffix = trim((string) $suffix);

        if ($suffix === '') {
            return null;
        }

        $quotedSuffix = preg_quote($suffix, '/');
        $suffixAlreadyInName = preg_match(
            '/(?:\(\s*'.$quotedSuffix.'\s*\)|,\s*'.$quotedSuffix.')\s*$/ui',
            trim($name)
        ) === 1;

        return $suffixAlreadyInName ? null : $suffix;
    }

    private function installerRecruitmentContext(Category $category): ?array
    {
        $root = $category;

        while ($root->parent_id) {
            $parent = Category::query()->find($root->parent_id);

            if (! $parent) {
                break;
            }

            $root = $parent;
        }

        return match ($root->slug) {
            'kotly' => ['service' => 'монтажом котлов', 'category' => 'Котлы'],
            'dymohody' => ['service' => 'монтажом дымоходов', 'category' => 'Дымоходы'],
            'pechki', 'kaminy' => ['service' => 'монтажом печей и каминов', 'category' => 'Печи и камины'],
            'komplektuyushhie-dlya-otopleniya' => ['service' => 'монтажом систем отопления', 'category' => 'Отопление'],
            default => null,
        };
    }

    private function heatPumpFaqSchema(): array
    {
        $items = [
            'Как подобрать мощность теплового насоса?' => 'Мощность подбирают по расчётным теплопотерям здания, а не только по площади. Учитывают утепление, окна, вентиляцию, температуру воздуха зимой, отопительные приборы, горячее водоснабжение и доступную электрическую мощность.',
            'Подходит ли тепловой насос для тёплого пола?' => 'Да. Водяной тёплый пол работает с низкой температурой подачи и создаёт благоприятные условия для эффективной работы теплового насоса.',
            'Можно ли подключить тепловой насос к радиаторам?' => 'Можно, если проверить теплоотдачу радиаторов при расчётной температуре подачи. Для высокотемпературных систем рассматривают увеличенные радиаторы или модели на R290.',
            'Чем отличаются тепловые насосы R32 и R290?' => 'R32 хорошо подходит для современных низкотемпературных систем. Линейка KOTLOV GE на R290 рассчитана в том числе на более высокую температуру подачи, поэтому её рассматривают для радиаторов и горячего водоснабжения.',
            'Нужен ли резервный источник отопления?' => 'Решение принимают по теплопотерям, расчётной температуре региона и требованиям к надёжности. Резервный котёл или встроенный электрический нагреватель может покрывать пики нагрузки и использоваться во время обслуживания.',
            'От чего зависит расход электричества?' => 'От температуры наружного воздуха и подачи, теплопотерь дома, режима горячего водоснабжения, настройки автоматики и качества монтажа. Чем ниже требуемая температура воды, тем выше потенциальная эффективность системы.',
        ];

        return collect($items)->map(fn (string $answer, string $question) => [
            '@type' => 'Question',
            'name' => $question,
            'acceptedAnswer' => [
                '@type' => 'Answer',
                'text' => $answer,
            ],
        ])->values()->all();
    }

    private function pelletBurnerFaqItems(): Collection
    {
        $items = [
            'Как подобрать мощность пеллетной горелки?' => 'Мощность подбирают по теплопотерям здания и рабочему диапазону котла. Горелка должна уверенно покрывать расчётную нагрузку, но не работать постоянно на минимальной мощности.',
            'Можно ли установить пеллетную горелку в существующий котёл?' => 'Во многих твердотопливных котлах это возможно после проверки размеров топки, дверцы, теплообменника, тяги дымохода и места для шнека. Совместимость нужно подтвердить до покупки.',
            'Что входит в комплект автоматизации?' => 'Комплектация зависит от модели. Обычно система включает горелку, контроллер, вентилятор, шнек подачи и датчики. Бункер, защита от обратного пламени и дополнительная автоматика могут поставляться отдельно.',
            'Как качество пеллет влияет на работу?' => 'Зольность, влажность и фракция влияют на стабильность горения, расход топлива и частоту очистки. Настройки автоматики корректируют под конкретное топливо.',
            'Как часто нужно обслуживать горелку?' => 'Периодичность зависит от качества пеллет, режима работы и конструкции горелки. Необходимо регулярно очищать зону горения и теплообменник, проверять подачу топлива и состояние дымохода.',
            'Можно ли заказать подбор и монтаж?' => 'Да. Специалист KOTLOV проверит котёл, требуемую мощность, дымоход и компоновку котельной, после чего предложит совместимый комплект и вариант монтажа.',
        ];

        return collect($items)->map(fn (string $answer, string $question) => [
            'question' => $question,
            'answer' => $answer,
        ])->values();
    }

    private function applyPelletPowerRange($query, Collection $attributeIds, string $rangeKey): void
    {
        $range = self::PELLET_POWER_RANGES[$rangeKey] ?? null;

        if (! $range || $attributeIds->isEmpty()) {
            return;
        }

        $query->whereHas('allAttributeValues', function ($attributeQuery) use ($attributeIds, $range) {
            $attributeQuery->whereIn('attribute_id', $attributeIds);
            $numericValue = "CAST(REPLACE(TRIM(SUBSTRING_INDEX(value, '-', -1)), ',', '.') AS DECIMAL(10,2))";

            if ($range['min'] !== null) {
                $attributeQuery->whereRaw($numericValue.' > ?', [$range['min']]);
            }
            if ($range['max'] !== null) {
                $attributeQuery->whereRaw($numericValue.' <= ?', [$range['max']]);
            }
        });
    }

    private function catalogFilterChips(
        Collection $brands,
        Collection $subcategories,
        Collection $attributes,
        ?string $mode,
        ?int $nicheWidth,
        bool $inStock
    ): array {
        $params = request()->except('page');
        $chips = [];
        $add = function (string $label, array $remaining) use (&$chips): void {
            $chips[] = [
                'label' => $label,
                'url' => url()->current().($remaining ? '?'.http_build_query($remaining) : '').'#catalog-products',
            ];
        };

        $brand = request('brand') && is_scalar(request('brand'))
            ? ($brands->find((int) request('brand')) ?? Brand::query()->find((int) request('brand')))
            : null;
        $subcategory = $subcategories->firstWhere('slug', request('subcategory'));
        foreach ([
            'in_stock' => $inStock ? 'В наличии' : null,
            'electric_mode' => $mode,
            'niche_width_max' => $nicheWidth ? 'Ниша до '.$nicheWidth.' мм' : null,
            'brand' => $brand?->name,
            'subcategory' => $subcategory?->name,
        ] as $key => $label) {
            if ($label !== null) {
                $add($label, request()->except('page', $key));
            }
        }

        foreach (['price_min' => 'Цена от ', 'price_max' => 'Цена до '] as $key => $label) {
            if (isset($params[$key]) && is_numeric($params[$key])) {
                $add($label.$params[$key].' BYN', request()->except('page', $key));
            }
        }

        $options = $attributes->flatMap->options->keyBy('id');
        foreach ((array) ($params['attr'] ?? []) as $attributeId => $selection) {
            $attribute = $attributes->find((int) $attributeId);
            if ($attribute === null) {
                continue;
            }
            $selectedOptions = array_filter((array) $selection, 'is_scalar');
            foreach ($selectedOptions as $id) {
                $option = $options->get((int) $id);
                if ($option === null || $this->normalizeFilterName($attribute->name)
                    !== $this->normalizeFilterName($attributes->find($option->attribute_id)?->name ?? '')) {
                    continue;
                }

                $remaining = $params;
                $remaining['attr'][$attributeId] = array_values(array_diff($selectedOptions, [$id]));
                $remaining['attr'] = array_filter($remaining['attr']);
                if ($remaining['attr'] === []) {
                    unset($remaining['attr']);
                }
                $add($attribute->name.' · '.$option->name, $remaining);
            }
        }

        return $chips;
    }

    private function electricFireplaceFilterLink(string $parameter, string $value, string $label, bool $active, int $count): array
    {
        $params = request()->except('page', $parameter);
        if (! $active) {
            $params[$parameter] = $value;
        }

        return [
            'url' => url()->current().($params ? '?'.http_build_query($params) : ''),
            'label' => $label,
            'count' => $count,
            'active' => $active,
        ];
    }

    private function prioritizeStockedModels(\Illuminate\Database\Eloquent\Builder $query, array $slugs): bool
    {
        $candidates = (clone $query)->reorder()->whereIn('products.slug', $slugs)->get()->keyBy('slug');
        $rank = [];
        foreach ($slugs as $slug) {
            $product = $candidates->get($slug);
            if ($product && $product->hasVerifiedPublicPrice() && $product->publicAvailabilityStatus() === Product::AVAILABILITY_IN_STOCK) {
                $rank[] = 'WHEN '.(int) $product->id.' THEN '.count($rank);
            }
        }
        if ($rank) {
            $query->orderByRaw('CASE products.id '.implode(' ', $rank).' ELSE '.count($rank).' END');
        }

        return $rank !== [];
    }

    private function collectCategoryAndDescendantIds(int $categoryId): Collection
    {
        $request = request();
        $categories = $request->attributes->get('catalog_category_children');
        if ($categories === null) {
            $categories = Category::where('is_active', true)
                ->get(['id', 'parent_id'])
                ->groupBy('parent_id');
            $request->attributes->set('catalog_category_children', $categories);
        }

        $ids = collect([$categoryId]);
        $queue = [$categoryId];

        while ($queue) {
            $parentId = array_shift($queue);

            foreach ($categories->get($parentId, collect()) as $child) {
                $ids->push($child->id);
                $queue[] = $child->id;
            }
        }

        return $ids->unique()->values();
    }

    private function normalizeFilterName(?string $value): string
    {
        return mb_strtolower(trim((string) $value));
    }
}
