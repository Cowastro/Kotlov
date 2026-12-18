<?php

namespace App\Http\Controllers;

use App\Models\Brand;
use App\Support\Catalog\EcokaminSeries;
use App\Services\SeoMetadataBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BrandController extends Controller
{
    public function index(Request $request)
    {
        // Все буквы для фильтра — только бренды с товарами
        $letters = Brand::whereHas('products', fn($q) => $q->orderable())
            ->selectRaw('UPPER(LEFT(name, 1)) as letter')
            ->distinct()
            ->orderBy('letter')
            ->pluck('letter');

        $totalCount = Brand::whereHas('products', fn($q) => $q->orderable())->count();

        $query = Brand::withCount(['products' => fn($q) => $q->orderable()])
            ->having('products_count', '>', 0)
            ->orderBy('name');

        if ($request->filled('letter')) {
            $query->whereRaw('UPPER(LEFT(name, 1)) = ?', [mb_strtoupper($request->letter)]);
        }

        $brands = $query->paginate(24)->withQueryString();

        $canonical = 'https://'.config('app.base_domain', 'kotlov.by').'/brands';

        return view('pages.brands', compact('brands', 'letters', 'totalCount', 'canonical'));
    }

    public function ecokamin(string $series)
    {
        return $this->show('ecokamin', $series);
    }

    public function show(string $slug, ?string $series = null)
    {
        // Редирект uppercase → lowercase
        if ($slug !== strtolower($slug)) {
            return redirect('/brands/' . strtolower($slug), 301);
        }

        $brand = Brand::whereRaw('LOWER(slug) = ?', [strtolower($slug)])->firstOrFail();

        $groups = EcokaminSeries::groups($brand);
        abort_if($series !== null && ! isset($groups[$series]), 404);
        $products = $brand->products()
            ->when($series, fn ($q) => $q->whereIn('products.id', $groups[$series]))
            ->orderable()
            ->withSupplierChannels()
            ->with(['category', 'brand:id,name,slug'])
            ->when($brand->slug === 'ecokamin', fn ($query) => $query->with('warehouseStocks.supplier.crmCounterparty.contactPoints'))
            ->orderByDesc('is_featured')
            ->orderByDesc('rating')
            ->when($brand->slug === 'ecokamin', fn ($q) => $q->orderBy('products.id'))
            ->paginate($series ? 60 : 24);

        $brandCategories = DB::table('products as p')
            ->join('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.brand_id', $brand->id)
            ->where('p.is_active', true)
            ->where('p.is_archived', false)
            ->where('p.price', '>', 0)
            ->where(function ($query) {
                $query->where('p.availability_status', 'check')
                    ->orWhere(function ($query) {
                        $query->where('p.availability_status', 'in_stock')
                            ->where('p.in_stock', true);
                    });
            })
            ->where('c.is_active', true)
            ->select(
                'c.name',
                'c.slug',
                DB::raw('COUNT(*) as products_count')
            )
            ->groupBy('c.id', 'c.name', 'c.slug')
            ->orderByDesc('products_count')
            ->orderBy('c.name')
            ->limit(8)
            ->get();

        $brandName = trim((string) ($brand->name ?: $brand->slug));
        $h1        = $brand->h1 ?: "Каталог {$brandName}";
        $seo = app(SeoMetadataBuilder::class);
        // Brand meta may use the %city% placeholder like categories: «купить в %city%» → «купить в Минске».
        $cityIn = view()->shared('cityIn') ?: 'в Беларуси';
        $title = $seo->title($seo->replaceCity($brand->meta_title, $cityIn), "{$brandName} — купить в Беларуси | KOTLOV");
        $description = $seo->description(
            $seo->replaceCity($brand->meta_description, $cityIn),
            "Каталог товаров бренда {$brandName}. Купить {$brandName} в Беларуси с доставкой. Гарантия, монтаж."
        );
        $canonicalBase = 'https://kotlov.by';
        $canonical = $canonicalBase . '/brands/' . strtolower($brand->slug);

        $intro = null;
        $breadcrumbs = [];
        if ($brand->slug === 'ecokamin') {
            $h1 = 'ЭкоКамин — каминные топки и печи-камины';
            $title = 'ЭкоКамин — купить топки и печи-камины в Минске | KOTLOV.BY';
            $description = 'Цены на топки и печи-камины ЭкоКамин в Беларуси. Сравните модели по размерам и остеклению, посмотрите фото проектов. Подбор дымохода, монтаж и доставка.';
            if ($series) {
                [$name, $category, $intro] = EcokaminSeries::SERIES[$series];
                $kind = $category === 'topki' ? 'Каминные топки' : ($series === 'rio' ? 'Камины' : 'Печи-камины');
                $h1 = "$kind ЭкоКамин $name";
                $title = "$h1 — купить в Минске, цены | KOTLOV.BY";
                $description = $seo->description("$h1 с доставкой по Беларуси. ".$intro, $h1);
                $canonical .= '/'.$series;
                $breadcrumbs[] = ['@type' => 'ListItem', 'position' => 4, 'name' => $h1, 'item' => $canonical];
            }
        }

        if ($brand->slug === 'ecokamin' && $products->currentPage() > 1) {
            abort_if($products->currentPage() > $products->lastPage(), 404);
            $canonical .= '?page='.$products->currentPage();
            $title = $h1.' — страница '.$products->currentPage().' | KOTLOV.BY';
            $description = 'Страница '.$products->currentPage().'. '.$description;
        }

        $schemaJson = json_encode([
            '@context'        => 'https://schema.org',
            '@type'           => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'Главная', 'item' => $canonicalBase . '/'],
                ['@type' => 'ListItem', 'position' => 2, 'name' => 'Бренды',  'item' => $canonicalBase . '/brands'],
                ['@type' => 'ListItem', 'position' => 3, 'name' => $brandName, 'item' => $canonicalBase.'/brands/'.strtolower($brand->slug)],
                ...$breadcrumbs,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // Link previews (Telegram, Viber, social) show the brand logo, not the generic site picture.
        $ogImage = filled($brand->logo) ? url($brand->image_url) : null;

        return view('pages.brand', compact('brand', 'groups', 'series', 'intro', 'products', 'brandCategories', 'h1', 'title', 'description', 'canonical', 'schemaJson', 'ogImage'));
    }
}
