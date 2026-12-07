<!-- Topbar -->
@php
    $navCategories = $navCategories ?? collect();
    $navBrands = $navBrands ?? collect();
    $canUseStaffWorkspace = \App\Services\StaffCatalogWorkspace::allowed(auth()->user());
@endphp
<div class="tf-topbar bg-dark site-topbar">
    <div class="container">
        <div class="site-topbar__inner text-white">

            <div class="site-topbar__city">
                <span class="icon icon-MapPin site-topbar__pin" aria-hidden="true"></span>
                @if($citySelectorEnabled ?? false)
                    <a href="#citySelector" data-bs-toggle="offcanvas" class="site-topbar__city-link text-white">
                        <span class="site-topbar__city-name">г. {{ $selectedCityName ?? $cityName ?? $geo ?? 'Минск' }}</span>
                        <i class="icon icon-CaretDown"></i>
                    </a>
                @else
                    <span class="site-topbar__city-link text-white" data-city-selector="static">
                        г. {{ $selectedCityName ?? $cityName ?? $geo ?? 'Минск' }}
                    </span>
                @endif
            </div>

            @unless($cityContact['online_only'] ?? false)
                <div class="site-topbar__service d-none d-md-block">Заказы онлайн 24/7</div>
            @endunless

            <div class="site-topbar__actions">
                @php
                    $headerPhone = $cityContact['phone_links'][0] ?? [
                        'href' => $pCall1 ?? '+375293777092',
                        'display' => $phone1 ?? '+375 (29) 377-70-92',
                    ];
                @endphp
                @if($cityContact['online_only'] ?? false)
                    @if(app(\App\Services\AfterHoursOnline::class)->active())
                    @php
                        $afterHoursDeadline = app(\App\Services\AfterHoursOnline::class)->discountDeadlineLabel();
                    @endphp
                    <a href="{{ route('cart') }}" class="site-topbar__phone text-white" data-analytics-event="online_discount_header_click" title="{{ $afterHoursDeadline }}. Менеджер подтвердит заказ в ближайшее рабочее время">Онлайн-заказ −3%</a>
                    @else
                    <span class="site-topbar__phone text-white" title="Менеджер подтвердит заказ в ближайшее рабочее время">Заказы только онлайн</span>
                    @endif
                @else
                    <a href="tel:{{ $headerPhone['href'] }}" class="site-topbar__phone text-white">
                        {{ $headerPhone['display'] }}
                    </a>
                @endif

                @if($canUseStaffWorkspace)
                <a href="{{ route('b2b.workspace') }}" class="site-topbar__b2b text-white" aria-label="B2B · подбор и заявки" title="Рабочий B2B-подбор">
                    <span class="site-topbar__b2b-label">Рабочий подбор / </span>B2B
                </a>
                @else
                <a href="/partners" class="site-topbar__b2b text-white">
                    <span class="site-topbar__b2b-label">Партнёрам / </span>B2B
                </a>
                @endif
            </div>

        </div>
    </div>
</div>
<!-- /Topbar -->

<!-- Header -->
<header class="tf-header header-s6 has-by-category">
    <div class="br-line fake-class bottom-0 d-xl-none "></div>

    <div class="header-inner_wrap">
        <div class="container">
            <div class="header-inner">
                <div class="box-open-menu-mobile mobile-header-tools d-xl-none">
                    <a href="#mobileMenu" data-bs-toggle="offcanvas" class="btn-open-menu" aria-label="Открыть каталог и меню" aria-controls="mobileMenu">
                        <i class="icon icon-List"></i>
                    </a>
                    <a href="#search" data-bs-toggle="modal"
                        class="mobile-header-search"
                        aria-label="Открыть умный поиск" title="Поиск">
                        <i class="icon icon-MagnifyingGlass" aria-hidden="true"></i>
                    </a>
                </div>

               <div class="header-left">
    <div class="box-open-header-bottom m-0 d-none d-xl-flex">
        <div class="btn-open-header-bottom cs-pointer">
            <i class="icon icon-List fs-24"></i>
        </div>
    </div>

    <a href="/" class="logo-site">
        <img loading="eager" decoding="async" width="150" height="30" src="{{ asset('img/logo-kotlov.png') }}" alt="KOTLOV">
    </a>

    <div class="d-none d-xl-block">
        <nav class="box-navigation">
            <ul class="box-nav-menu">

                <!-- MAIN MENU -->
                <li class="menu-item">
                    <a href="/installers" class="item-link">
                        <span class="text cus-text">Монтаж</span>
                    </a>
                </li>

                <li class="menu-item">
                    <a href="/brands" class="item-link">
                        <span class="text cus-text">Бренды</span>
                    </a>
                </li>

                <li class="menu-item">
                    <a href="/akcii" class="item-link">
                        <span class="text cus-text">Акции</span>
                    </a>
                </li>

                <li class="menu-item">
                    <a href="/blog" class="item-link">
                        <span class="text cus-text">Статьи</span>
                    </a>
                </li>

                <li class="menu-item">
                    <a href="/baza-znaniy" class="item-link">
                        <span class="text cus-text">База знаний</span>
                    </a>
                </li>

                <li class="menu-item">
                    <a href="/dostavka" class="item-link">
                        <span class="text cus-text">Доставка</span>
                    </a>
                </li>

                <li class="menu-item">
                    <a href="/contacts" class="item-link">
                        <span class="text cus-text">Контакты</span>
                    </a>
                </li>

            </ul>
        </nav>
    </div>
</div>

                <div class="header-right">
                    <ul class="nav-icon-list d-xl-none">
                        <li>
                            @auth
                                <a href="{{ route('account') }}" class="nav-icon-item link"
                                    aria-label="Личный кабинет" title="Личный кабинет">
                                    <i class="icon icon-User" aria-hidden="true"></i>
                                </a>
                            @else
                                <a href="#sign" data-bs-toggle="modal" class="nav-icon-item link"
                                    aria-label="Войти в аккаунт" title="Войти">
                                    <i class="icon icon-User"></i>
                                </a>
                            @endauth
                        </li>

                        <li class="d-none d-sm-block">
                            <a href="/wishlist" class="nav-icon-item link wishlist-link" aria-label="Избранное">
                                <i class="icon icon-HeartStraight"></i>
                                <span class="count wishlist-count">{{ $wishlistCount ?? 0 }}</span>
                            </a>
                        </li>

                        <li>
                            <a href="#shoppingCart" data-bs-toggle="offcanvas" class="nav-icon-item link shop-cart" aria-label="Открыть корзину">
                                <i class="icon icon-Handbag"></i>
                                <span class="count">
                                    {{ $cartCount ?? 0 }}
                                </span>
                            </a>
                        </li>
                    </ul>
                </div>
            </div>

            <div class="br-line d-none d-xl-flex"></div>

        </div>
    </div>

   <div class="header-bottom_wrap d-none d-xl-block">
    <div class="container">
        <div class="header-bottom">

            <div class="col-left">
                <div class="nav-category-wrap main-action-active">
                    <button type="button" class="btn-nav-drop btn-active text-nowrap radius-8" aria-expanded="false" aria-controls="desktop-catalog">
                        <i class="icon icon-List fs-24"></i>
                        <span class="name-category fw-medium">Каталог товаров</span>
                    </button>

                    <ul id="desktop-catalog" class="box-nav-category active-item radius-12">

                        @foreach ($navCategories as $rootCat)
                            @php
                                $icons = config('navigation.icons', []);
                                $iconClasses = config('navigation.icon_classes', []);
                                $editorial = config('navigation.editorial.' . $rootCat->slug, []);
                                $liveCategoryUrls = $navCategoryUrls ?? [];
                                $isLiveCategoryUrl = function (?string $url) use ($liveCategoryUrls) {
                                    $path = parse_url((string) $url, PHP_URL_PATH);

                                    if (! is_string($path) || $path === '') {
                                        return true;
                                    }

                                    $servicePaths = ['/akcii', '/brands', '/catalog', '/contacts', '/dostavka', '/installers', '/blog'];

                                    if (in_array($path, $servicePaths, true)) {
                                        return true;
                                    }

                                    return isset($liveCategoryUrls[$path]);
                                };
                                $editorial = collect($editorial)
                                    ->map(function ($block) use ($isLiveCategoryUrl) {
                                        $block['links'] = collect($block['links'] ?? [])
                                            ->filter(fn ($link) => $isLiveCategoryUrl($link['url'] ?? null))
                                            ->values()
                                            ->all();

                                        return $block;
                                    })
                                    ->filter(fn ($block) => ! empty($block['links']))
                                    ->values()
                                    ->all();
                                $icon = $icons[$rootCat->slug] ?? null;
                                $iconFile = $icon ? pathinfo($icon, PATHINFO_FILENAME) : null;
                                $iconClass = $iconClasses[$rootCat->slug] ?? null;
                                $children = $rootCat->children->where('is_active', true)->values();
                                $cols = config('navigation.columns.' . $rootCat->slug, 2);
                                // A large section: one column per group of config('navigation.groups'), at most 10 links each.
                                $navGroups = \App\Support\CategoryNavigationGroups::for($rootCat->slug, $children);
                                if ($navGroups->isNotEmpty()) {
                                    $editorial = [];
                                    $childGroups = $navGroups->map(fn ($group) => [
                                        'title' => $group['title'],
                                        'items' => $group['items']->take(10),
                                        'more' => max(0, $group['items']->count() - 10),
                                    ]);
                                    $renderedCols = max(1, min(3, $childGroups->count()));
                                } else {
                                    $maxChildColumns = count($editorial) > 0 ? 1 : max(1, min(3, $cols));
                                    $childColumnCount = min(
                                        $maxChildColumns,
                                        max(1, (int) ceil(min($children->count(), 30) / 8))
                                    );
                                    $visibleChildren = $children->take($childColumnCount * 10);
                                    $chunks = $visibleChildren->isEmpty()
                                        ? collect()
                                        : $visibleChildren->chunk((int) ceil($visibleChildren->count() / $childColumnCount))->values();
                                    $childGroups = $chunks->map(fn ($chunk, $index) => [
                                        'title' => $index === 0 ? $rootCat->name : 'Ещё разделы',
                                        'items' => $chunk,
                                        'more' => $index === $chunks->count() - 1 ? $children->count() - $visibleChildren->count() : 0,
                                    ]);
                                    $renderedCols = max(1, min($cols, $childGroups->count() + count($editorial)));
                                }
                                $hasChildren = $children->count() > 0 || count($editorial) > 0;
                            @endphp

                            <li class="{{ $hasChildren ? 'has-sub-nav-category' : '' }}">
                                <a href="/{{ $rootCat->slug }}" class="nav-category_link">
                                    <span class="d-flex align-items-center gap-2">
                                        @if ($iconFile)
                                            <img src="{{ asset('assets/icon/catalog/'.$iconFile.'.svg') }}"
                                                alt="{{ $rootCat->name }}"
                                                class="cat-icon" width="28" height="28" loading="lazy" decoding="async">
                                        @elseif ($iconClass)
                                            <i class="icon {{ $iconClass }} cat-icon cat-icon--font"></i>
                                        @endif
                                        <span>{{ $rootCat->name }}</span>
                                    </span>
                                    @if ($hasChildren)
                                        <i class="icon icon-CaretRightThin"></i>
                                    @endif
                                </a>

                                @if ($hasChildren)
                                    @php $promo = config('navigation.promo.' . $rootCat->slug, null); @endphp
                                    <div class="sub-nav-category">
                                        <div class="mega-inner">

                                            {{-- Левая/центральная зона: подкатегории + editorial --}}
                                            <div class="mega-links">
                                                <div class="tf-grid-layout xl-col-{{ $renderedCols }}">
                                                    @foreach ($childGroups as $childGroup)
                                                        <div class="sub-nav-category_list {{ $childGroups->count() > 1 ? 'sub-nav-category_list--grouped' : '' }}">
                                                            <div class="sub-nav__title fw-semibold">
                                                                {{ $childGroup['title'] }}
                                                            </div>
                                                            @foreach ($childGroup['items'] as $child)
                                                                <a href="/{{ $child->slug }}" class="sub-nav__link tf-btn-line">
                                                                    {{ $child->name }}
                                                                </a>
                                                                @if ($child->relationLoaded('materialLinks'))
                                                                    @include('partials.threaded-fitting-material-links', ['materialLinks' => $child->materialLinks])
                                                                @endif
                                                            @endforeach
                                                            @if ($childGroup['more'] > 0)
                                                                <a href="/{{ $rootCat->slug }}" class="sub-nav__link tf-btn-line cl-text-2">
                                                                    Ещё {{ $childGroup['more'] }} →
                                                                </a>
                                                            @endif
                                                        </div>
                                                    @endforeach

                                                    @foreach ($editorial as $block)
                                                        <div class="sub-nav-category_list">
                                                            <div class="sub-nav__title fw-semibold">{{ $block['title'] }}</div>
                                                            @foreach ($block['links'] as $link)
                                                                <a href="{{ $link['url'] }}" class="sub-nav__link tf-btn-line">
                                                                    {{ $link['name'] }}
                                                                </a>
                                                            @endforeach
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </div>

                                            {{-- Правая promo-колонка --}}
                                            <div class="mega-promo">
                                                @if ($promo)
                                                    @php
                                                        $promoCta = collect($promo['cta'] ?? [])
                                                            ->filter(fn ($link) => $isLiveCategoryUrl($link['url'] ?? null))
                                                            ->values();
                                                        $promoBanner = $promo['banner'] ?? null;
                                                    @endphp
                                                    @if (!empty($promo['brands']))
                                                        @php
                                                            $validBrands = collect($promo['brands'])
                                                                ->map(fn($name) => $navBrands[Str::slug($name)] ?? null)
                                                                ->filter();
                                                        @endphp
                                                        @if($validBrands->isNotEmpty())
                                                            <div class="mega-promo__section">
                                                                <div class="mega-promo__label">Популярные бренды</div>
                                                                <div class="mega-promo__brands">
                                                                    @foreach ($validBrands as $brand)
                                                                        <a href="/brands/{{ $brand->slug }}" class="mega-brand-chip">{{ $brand->name }}</a>
                                                                    @endforeach
                                                                </div>
                                                            </div>
                                                        @endif
                                                    @endif

                                                    @if (!empty($promoBanner) && $isLiveCategoryUrl($promoBanner['url'] ?? null))
                                                        <a href="{{ $promo['banner']['url'] }}" class="mega-promo__banner">
                                                            <img src="{{ asset('img/' . $promo['banner']['img']) }}"
                                                                 alt="{{ $promo['banner']['title'] }}"
                                                                 loading="lazy">
                                                            <span class="mega-promo__banner-label">{{ $promo['banner']['title'] }}</span>
                                                        </a>
                                                    @endif

                                                    @if ($promoCta->isNotEmpty())
                                                        <div class="mega-promo__cta">
                                                            @foreach ($promoCta as $link)
                                                                <a href="{{ $link['url'] }}" class="mega-promo__cta-link">
                                                                    {{ $link['name'] }} →
                                                                </a>
                                                            @endforeach
                                                        </div>
                                                    @endif
                                                @else
                                                    {{-- Дефолтная promo-панель --}}
                                                    <div class="mega-promo__section">
                                                        <div class="mega-promo__label">Быстрые ссылки</div>
                                                        <div class="mega-promo__cta">
                                                            <a href="/akcii" class="mega-promo__cta-link">Акции и скидки →</a>
                                                            <a href="/installers" class="mega-promo__cta-link">Монтаж →</a>
                                                            <a href="/brands" class="mega-promo__cta-link">Все бренды →</a>
                                                        </div>
                                                    </div>
                                                    <a href="/akcii" class="mega-promo__banner">
                                                        <img src="{{ asset('img/banners/banner-sale.jpg') }}"
                                                             alt="Акции" loading="lazy">
                                                        <span class="mega-promo__banner-label">Акции и спецпредложения</span>
                                                    </a>
                                                @endif

                                                {{-- Общая ссылка «Монтаж» всегда внизу --}}
                                                <a href="/installers" class="mega-promo__install-cta">
                                                    <span>Монтаж и установка</span>
                                                    <span class="mega-promo__install-sub">Профессиональный монтаж по Беларуси</span>
                                                </a>
                                            </div>

                                        </div>
                                    </div>
                                @endif
                            </li>
                        @endforeach

                        <li>
                            <a href="/catalog" class="nav-category_link">
                                Весь каталог
                            </a>
                        </li>
                    </ul>
                </div>
            </div>

            <div class="col-center">
                <form action="/search" method="get" class="form_search-product style-2 radius-8" autocomplete="off">
                    <label for="header-search-input" class="quick-search-label">Умный поиск</label>
                    <span class="br-line type-vertical"></span>
                    <fieldset class="fieldset-search" style="position:relative;flex:1;">
                        <input class="ipt" type="text" name="q" id="header-search-input"
                            placeholder="Товар, артикул или категория" autocomplete="off">
                        <button type="submit" class="btn-action">
                            <i class="icon icon-MagnifyingGlass"></i>
                        </button>
                        <div id="search-suggest" class="search-suggest-dropdown"></div>
                    </fieldset>
                </form>
            </div>

            <div class="col-right">
                <ul class="nav-icon-list">
                    <li class="position-relative">
                        @auth
                            {{-- Залогинен: дропдаун с кабинетом и выходом --}}
                            <div class="dropdown">
                                <a href="#" class="nav-icon-item link has-text dropdown-toggle"
                                    data-bs-toggle="dropdown" aria-expanded="false"
                                    style="text-decoration:none;">
                                    <i class="icon icon-User"></i>
                                    <span class="d-none d-md-block header-account-identity">
                                        <span>{{ Str::limit(Auth::user()->name, 12) }}</span>
                                        @if($canUseStaffWorkspace)<small>{{ Auth::user()->isAdmin() ? 'Администратор' : 'Менеджер CRM' }}</small>@endif
                                    </span>
                                </a>
                                <ul class="dropdown-menu dropdown-menu-end account-quick-menu">
                                    @if($canUseStaffWorkspace)
                                        <li class="account-workspace-role">{{ Auth::user()->isAdmin() ? 'Администратор' : 'Менеджер CRM' }}</li>
                                        <li><a class="dropdown-item account-workspace-entry" href="{{ route('b2b.workspace') }}"><i class="icon icon-SquaresFour me-2" aria-hidden="true"></i> B2B · подбор и заявки</a></li>
                                        <li><a class="dropdown-item" href="{{ route('selections.index') }}"><i class="icon icon-Handbag me-2" aria-hidden="true"></i> Мои заявки</a></li>
                                        <li><hr class="dropdown-divider"></li>
                                    @endif
                                    @if (Auth::user()->is_active && Auth::user()->isManager())
                                        <li>
                                            <a class="dropdown-item" href="/admin">
                                                <i class="icon icon-Gear me-2"></i> Открыть админку
                                            </a>
                                        </li>
                                        <li><hr class="dropdown-divider"></li>
                                    @endif
                                    <li>
                                        <a class="dropdown-item" href="/account">
                                            <i class="icon icon-User me-2"></i> Личный кабинет
                                        </a>
                                    </li>
                                    <li>
                                        <a class="dropdown-item" href="/wishlist">
                                            <i class="icon icon-HeartStraight me-2"></i> Избранное
                                        </a>
                                    </li>
                                    <li><hr class="dropdown-divider"></li>
                                    <li>
                                        <form action="/logout" method="POST">
                                            @csrf
                                            <button type="submit" class="dropdown-item text-danger">
                                                <i class="icon icon-SignOut me-2"></i> Выйти
                                            </button>
                                        </form>
                                    </li>
                                </ul>
                            </div>
                        @else
                            {{-- Не залогинен: открываем модалку входа --}}
                            <a href="#sign" data-bs-toggle="modal" class="nav-icon-item link has-text">
                                <i class="icon icon-User"></i>
                                <span class="d-none d-md-block">Войти</span>
                            </a>
                        @endauth
                    </li>

                    <li class="d-none d-sm-block">
                        <a href="/wishlist" class="nav-icon-item link wishlist-link" aria-label="Избранное">
                            <i class="icon icon-HeartStraight"></i>
                            <span class="count wishlist-count">{{ $wishlistCount ?? 0 }}</span>
                        </a>
                    </li>

                    <li>
                        <a href="#shoppingCart" data-bs-toggle="offcanvas" class="nav-icon-item link shop-cart" aria-label="Открыть корзину">
                            <i class="icon icon-Handbag"></i>
                            <span class="count">{{ $cartCount ?? 0 }}</span>
                        </a>
                    </li>
                </ul>
            </div>

        </div>
    </div>
</div>
</header>
<!-- /Header -->
