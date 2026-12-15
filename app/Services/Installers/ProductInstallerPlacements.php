<?php

namespace App\Services\Installers;

use App\Models\Category;
use App\Models\City;
use App\Models\InstallerPlacement;
use App\Models\Product;
use App\Services\CityContactResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Installers offered on a product card: by the visitor's city as the site determines it and by the product's
 * category with its parent categories.
 */
class ProductInstallerPlacements
{
    public function __construct(private CityContactResolver $cities) {}

    /** @return Collection<int, InstallerPlacement> */
    public function forProduct(Product $product, ?City $city): Collection
    {
        if (! $city?->exists || ! $product->category_id || ! $product->is_active || $product->is_archived) {
            return collect();
        }

        return InstallerPlacement::query()->live()
            ->where('city_id', $city->id)
            ->whereIn('category_id', $this->categoryChain($product))
            ->with('installerProfile')
            ->orderByDesc('is_advertisement')->orderBy('sort')->orderBy('id')
            ->get()
            ->unique('installer_profile_id')
            ->values();
    }

    /**
     * The visitor's city as the site shows it («Где купить в …»): a city subdomain, the city selector,
     * otherwise the city detected by IP, otherwise Minsk.
     */
    public function currentCity(Request $request): ?City
    {
        $slug = (string) $request->attributes->get('storefront_city_slug', '');
        if ($slug !== '' && preg_match('/^[a-z0-9-]+$/', $slug) === 1) {
            return $this->cities->selectableCity($slug);
        }

        return $this->cities->resolve($request)['city'];
    }

    public function specializationForProduct(Product $product): string
    {
        $slugs = Category::query()->whereIn('id', $this->categoryChain($product))->pluck('slug');
        foreach ([
            'pechi-dlya-bani' => 'sauna', 'kotly-na-pelletah' => 'pellet', 'pelletnye-gorelki' => 'pellet',
            'tverdotoplivnye' => 'solid_fuel', 'teplovyie-nasosyi' => 'heatpump',
            'topki' => 'fireplace', 'elektrokamini' => 'fireplace', 'pechki' => 'fireplace',
            'dymohody' => 'chimney', 'radiatory' => 'radiators', 'teplyj-pol' => 'underfloor',
        ] as $slug => $kind) {
            if ($slugs->contains($slug)) {
                return $kind;
            }
        }

        return 'heating';
    }

    /** @return list<int> */
    private function categoryChain(Product $product): array
    {
        $ids = [];
        $category = $product->relationLoaded('category') ? $product->category : Category::query()->find($product->category_id);
        for ($depth = 0; $category && $depth < 6; $depth++) {
            $ids[] = (int) $category->id;
            $category = $category->parent_id ? Category::query()->find($category->parent_id) : null;
        }

        return $ids;
    }
}
