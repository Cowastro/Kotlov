<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Support\Collection;

/**
 * «Котельная под ключ»: a whole boiler room from a few answers.
 *
 * The boiler comes from the storefront AI selector (three catalogue options). Everything around it follows fixed
 * engineering rules — built-in parts of a wall-hung gas boiler are not doubled, a floor-standing boiler gets its
 * expansion tank, pump and safety group, underfloor heating gets a mixing group, and so on. Only real, orderable
 * catalogue cards with a confirmed price are offered; installation is shown «from» only when the shop set a price.
 */
class BoilerRoomKitBuilder
{
    public const FUELS = [
        'gas' => 'Газ',
        'electric' => 'Электричество',
        'solid' => 'Дрова / уголь',
        'pellet' => 'Пеллеты',
    ];

    public const HOT_WATER = [
        'none' => 'Не нужна',
        'combi' => 'От двухконтурного котла',
        'cylinder' => 'Бойлер косвенного нагрева',
    ];

    public const HEATING = [
        'radiators' => 'Радиаторы',
        'floor' => 'Тёплый пол',
        'mixed' => 'Радиаторы и тёплый пол',
    ];

    public const INSTALL_SETTING = 'boiler_room_install_from_';

    private const ROLE_LABELS = ['optimal' => 'Оптимум', 'economy' => 'Эконом', 'reserve' => 'Альтернатива'];

    /** @var array<string, list<int>> */
    private array $categoryIds = [];

    public function __construct(private readonly PublicAiProductSelection $selection) {}

    /**
     * @param  array{area: int, floors: int, fuel: string, hot_water: string, heating: string, has_chimney: bool}  $input
     * @return array<string, mixed>
     */
    public function build(array $input): array
    {
        $power = $this->power($input);
        $intent = $this->intent($input, $power);
        $boilers = $this->selection->recommend($intent, $input['fuel'] === 'gas' ? 'gas_boiler' : 'boiler', $this->boilerAnswers($input))['products'] ?? [];

        // Labelled by price so «Эконом» is always the cheapest kit.
        $variants = collect($boilers)
            ->map(fn (array $boiler): array => $this->variant($boiler, $input, $power))
            ->sortBy('equipment_total')
            ->values();
        $labels = match ($variants->count()) {
            1 => [['optimal', 'Оптимум']],
            2 => [['economy', 'Эконом'], ['optimal', 'Оптимум']],
            default => [['economy', 'Эконом'], ['optimal', 'Оптимум'], ['premium', 'Премиум']],
        };
        $variants = $variants->map(fn (array $variant, int $index): array => array_replace($variant, [
            'role' => $labels[min($index, count($labels) - 1)][0],
            'label' => $labels[min($index, count($labels) - 1)][1],
        ]))->all();

        return [
            'intent' => $intent,
            'power_kw' => $power,
            'summary' => 'Нужная мощность котла — около '.$power.' кВт (≈1 кВт на 10 м²'.($input['hot_water'] === 'cylinder' ? ' + запас на нагрев бойлера' : '').').',
            'variants' => $variants,
            'install_from' => $this->installFrom($input['fuel']),
        ];
    }

    public function installFrom(string $fuel): ?float
    {
        $value = (float) str_replace(',', '.', (string) Setting::get(self::INSTALL_SETTING.$fuel, ''));

        return $value > 0 ? $value : null;
    }

    /** @param array<string, mixed> $input */
    public function power(array $input): int
    {
        $power = $input['area'] / 10 * ($input['hot_water'] === 'cylinder' ? 1.2 : 1.0);

        return (int) max(6, ceil($power));
    }

    /**
     * @param  array<string, mixed>  $boiler  storefront selector product payload
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function variant(array $boiler, array $input, int $power): array
    {
        $boilerProduct = Product::query()->with('category:id,slug')->find($boiler['id']);
        $wallHung = $input['fuel'] === 'gas' && $boilerProduct && $this->isWallHung($boilerProduct);
        $items = [$this->line('Котёл', $boiler, $boiler['reason'] ?? '')];
        $notes = [];

        $systemLitres = $power * match ($input['heating']) {
            'floor' => 20,
            'mixed' => 17,
            default => 13,
        };
        // A wall-hung boiler has its own pump, expansion tank and safety valve. Its 8 l tank (≈4 l working volume,
        // water expands ≈3% when heated) covers about 130 l of system water; above that an extra tank is needed.
        if (! $wallHung || $systemLitres > 130) {
            $tankLitres = (int) ceil($systemLitres * 0.12);
            if ($tank = $this->tank($tankLitres)) {
                $items[] = $this->line('Расширительный бак', $tank, 'Объём системы ≈ '.$systemLitres.' л, бак не меньше '.$tankLitres.' л.');
            }
        }
        if (! $wallHung) {
            $bigHouse = $input['area'] > 150 || $input['floors'] > 1;
            if ($pump = $this->pick(['tsirkulyatsionnyie'], $bigHouse ? '/\b25[-\/]6/u' : '/\b25[-\/]4/u')) {
                $items[] = $this->line('Циркуляционный насос', $pump, $bigHouse ? 'Напор 6 м — для дома больше 150 м² или в несколько этажей.' : 'Напор 4 м — для небольшого одноэтажного дома.');
            }
            $safetyPattern = $power <= 50 ? '/группа безопасности котла.*(до 50|латунь)/iu' : '/группа безопасности котла.*до 100/iu';
            if ($safety = $this->pick(['gruppy-bystrogo-montazha-kotelnyx', 'predokhranitelnaya-i-reguliruyushchaya-armatura'], $safetyPattern)) {
                $items[] = $this->line('Группа безопасности котла', $safety, 'Манометр, воздухоотводчик и сбросной клапан на подаче.');
            }
        }
        if (in_array($input['heating'], ['floor', 'mixed'], true)) {
            if ($group = $this->pick(['gruppy-bystrogo-montazha-kotelnyx'], '/насосная группа.*смесит/iu')) {
                $items[] = $this->line('Смесительная группа тёплого пола', $group, 'Держит в тёплом полу безопасные 35–45 °C.');
            }
        }
        if ($input['heating'] === 'mixed') {
            if ($separator = $this->pick(['gidravlicheskie-razdeliteli-i-kollektory', 'gruppy-bystrogo-montazha-kotelnyx'], '/гидравлический разделитель/iu')) {
                $items[] = $this->line('Гидрострелка', $separator, 'Развязывает контуры радиаторов и тёплого пола.');
            }
        }
        if ($input['hot_water'] === 'cylinder') {
            $volume = $input['area'] <= 150 ? 100 : 150;
            if ($cylinder = $this->pick(['kosvennye'], '/(?<!\d)'.$volume.'(?!\d)/u')) {
                $items[] = $this->line('Бойлер косвенного нагрева', $cylinder, $volume.' л — горячая вода для семьи '.($volume === 100 ? '2–3' : '3–5').' человек.');
            }
            if ($cylinderSafety = $this->pick(['predokhranitelnaya-i-reguliruyushchaya-armatura', 'gruppy-bystrogo-montazha-kotelnyx'], '/группа безопасности бойлера/iu')) {
                $items[] = $this->line('Группа безопасности бойлера', $cylinderSafety, 'Обязательна на входе холодной воды в бойлер.');
            }
        }

        $chimneyIncluded = $boilerProduct && preg_match('/(с|в комплекте с|комплект[а-я]*\s+с)\s+дымоход/iu', $boilerProduct->name);
        if (! $input['has_chimney'] && $chimneyIncluded) {
            $notes[] = ['title' => 'Дымоход', 'text' => 'Уже входит в комплект котла.', 'url' => null];
        } elseif (! $input['has_chimney']) {
            if ($wallHung) {
                $brand = mb_strtolower((string) ($boilerProduct?->brand?->name ?? ''));
                $coax = $this->pick(['koaxial-dymoxod'], '/(коаксиальн|60\/100).*(комплект|универсальн|оригинальн)|(комплект|универсальн).*60\/100/iu', $brand);
                if ($coax) {
                    $items[] = $this->line('Коаксиальный дымоход 60/100', $coax, 'Комплект для вывода через стену для турбированного котла.');
                }
            } elseif ($input['fuel'] === 'gas') {
                $notes[] = ['title' => 'Дымоход', 'text' => 'Для напольного или парапетного газового котла дымоход зависит от его типа — подберите в калькуляторе или уточните у монтажника.', 'url' => '/podbor-dymohoda'];
            } elseif ($input['fuel'] !== 'electric') {
                $notes[] = ['title' => 'Дымоход', 'text' => 'Зависит от высоты дома и места выхода — соберите в калькуляторе дымохода.', 'url' => '/podbor-dymohoda'];
            }
        }

        $equipment = round(collect($items)->sum(fn (array $item): float => (float) $item['price'] * $item['quantity']), 2);
        $install = $this->installFrom($input['fuel']);

        return [
            'role' => $boiler['role'] ?? 'optimal',
            'label' => self::ROLE_LABELS[$boiler['role'] ?? 'optimal'] ?? 'Вариант',
            'items' => $items,
            'notes' => $notes,
            'equipment_total' => $equipment,
            'install_from' => $install,
            'total_from' => $install !== null ? round($equipment + $install, 2) : null,
            'can_add_all' => collect($items)->every(fn (array $item): bool => (bool) $item['can_add_to_cart']),
        ];
    }

    /** @param array<string, mixed> $product */
    private function line(string $role, array|Product $product, string $why): array
    {
        if ($product instanceof Product) {
            $product = [
                'id' => (int) $product->id,
                'name' => (string) $product->name,
                'price' => (float) $product->price,
                'price_formatted' => number_format((float) $product->price, 2, '.', ' ').' '.($product->currency ?: 'BYN'),
                'availability' => $product->publicAvailabilityLabel(),
                'image' => $product->image_url,
                'url' => '/'.($product->category?->slug ?: 'catalog').'/'.$product->slug,
                'can_add_to_cart' => $product->canBeAddedToCart(),
            ];
        }

        return [
            'role' => $role,
            'id' => (int) $product['id'],
            'name' => (string) $product['name'],
            'price' => (float) ($product['price'] ?? 0),
            'price_formatted' => (string) ($product['price_formatted'] ?? ''),
            'availability' => (string) ($product['availability'] ?? ''),
            'image' => $product['image'] ?? null,
            'url' => (string) $product['url'],
            'quantity' => 1,
            'can_add_to_cart' => (bool) ($product['can_add_to_cart'] ?? false),
            'why' => $why,
        ];
    }

    /** Smallest orderable expansion tank (not a flat one, not a water accumulator) of at least the given volume. */
    private function tank(int $litres): ?Product
    {
        return $this->candidates(['membrannye-baki'])
            ->filter(fn (Product $product): bool => preg_match('/расширительн/iu', $product->name) && ! preg_match('/плоск|гидроаккум|фланец/iu', $product->name))
            ->map(fn (Product $product): array => ['product' => $product, 'litres' => $this->litres($product->name)])
            ->filter(fn (array $row): bool => $row['litres'] !== null && $row['litres'] >= $litres)
            ->sortBy([['litres', 'asc'], [fn (array $row): float => (float) $row['product']->price, 'asc']])
            ->first()['product'] ?? null;
    }

    private function litres(string $name): ?int
    {
        return preg_match('/(?:VT|РВ|ВТ|\b)\s?(\d{1,3})\s*(?:л\b|Н?\b)/u', $name, $match) ? (int) $match[1] : null;
    }

    /** Cheapest orderable card in the categories whose name matches; a card naming the preferred brand wins. */
    private function pick(array $slugs, string $pattern, string $preferBrand = ''): ?Product
    {
        $matches = $this->candidates($slugs)->filter(fn (Product $product): bool => (bool) preg_match($pattern, $product->name));
        if ($preferBrand !== '') {
            $branded = $matches->filter(fn (Product $product): bool => str_contains(mb_strtolower($product->name), $preferBrand));
            if ($branded->isNotEmpty()) {
                $matches = $branded;
            }
        }

        return $matches->sortBy(fn (Product $product): float => (float) $product->price)->first();
    }

    /** @return Collection<int, Product> */
    private function candidates(array $slugs): Collection
    {
        return Product::query()
            ->active()->notArchived()
            ->withSupplierChannels()
            ->with(['category:id,slug'])
            ->whereIn('category_id', $this->categoryIds($slugs))
            ->where('price', '>', 0)
            ->where('requires_price_confirmation', false)
            ->get()
            ->filter(fn (Product $product): bool => $product->canBeAddedToCart())
            ->values();
    }

    /** @return list<int> */
    private function categoryIds(array $slugs): array
    {
        $key = implode(',', $slugs);
        if (! isset($this->categoryIds[$key])) {
            $ids = Category::query()->whereIn('slug', $slugs)->pluck('id')->all();
            $children = $ids === [] ? [] : Category::query()->whereIn('parent_id', $ids)->pluck('id')->all();
            $this->categoryIds[$key] = array_values(array_unique([...$ids, ...$children]));
        }

        return $this->categoryIds[$key];
    }

    /**
     * Wall-hung (turbo, with built-in pump and tank) vs floor-standing / parapet gas boilers such as
     * «Житомир АДГВ», «АОГВ», «КС-Г…» that need the full set of piping parts.
     */
    private function isWallHung(Product $product): bool
    {
        $name = mb_strtolower($product->name);
        $slug = mb_strtolower((string) ($product->category?->slug ?? ''));
        if (str_contains($slug, 'napol') || str_contains($slug, 'parapet')
            || preg_match('/напольн|парапетн|аогв|адгв|кс-г|житомир|атмосферн/u', $name)) {
            return false;
        }

        return true;
    }

    /** @param array<string, mixed> $input */
    private function boilerAnswers(array $input): array
    {
        $area = (string) (int) round($this->power($input) * 10);
        if ($input['fuel'] === 'gas') {
            return [
                'area' => $area,
                'hot_water' => match ($input['hot_water']) {
                    'combi' => 'Да, от котла',
                    'cylinder' => 'Уже есть бойлер',
                    default => 'Нет',
                },
                'chimney' => $input['has_chimney'] ? 'Пока не знаю' : 'Коаксиальный',
            ];
        }

        return [
            'fuel' => self::FUELS[$input['fuel']],
            'area' => $area,
            'hot_water' => $input['hot_water'] === 'none' ? 'Нет' : 'Да',
        ];
    }

    /** @param array<string, mixed> $input */
    private function intent(array $input, int $power): string
    {
        return 'Котельная под ключ: дом '.$input['area'].' м², этажей '.$input['floors'].', '.mb_strtolower(self::FUELS[$input['fuel']])
            .', отопление — '.mb_strtolower(self::HEATING[$input['heating']]).', горячая вода — '.mb_strtolower(self::HOT_WATER[$input['hot_water']])
            .', котёл около '.$power.' кВт';
    }
}
