@extends('layouts.amerce')

@section('content')
@php
    $clientTypeLabel = $user->client_type_label ?? 'Розничный клиент';
    $isB2bPreview = $user->isAdmin() && request()->boolean('b2b-preview');
    $isPartnerView = $user->isB2B() || $isB2bPreview;
    $canUseStaffWorkspace = \App\Services\StaffCatalogWorkspace::allowed($user);
@endphp

{{-- Кнопка открытия сайдбара на мобиле --}}
<div class="btn-sidebar-mb d-lg-none left">
    <button data-bs-toggle="offcanvas" data-bs-target="#mbSidebar">
        <i class="icon icon-sidebar"></i>
    </button>
</div>

<main id="wrapper">

    <section class="section-page-title text-center flat-spacing-2 pb-0">
        <div class="container">
            <div class="main-page-title">
                <div class="breadcrumbs">
                    <a href="/" class="text-caption-01 cl-text-3 link">Главная</a>
                    <i class="icon icon-CaretRightThin cl-text-3"></i>
                    <p class="text-caption-01">Личный кабинет</p>
                </div>
                <h3>Личный кабинет</h3>
                <p class="text-body-1 cl-text-2">
                    Управляйте профилем, отслеживайте заказы и обновляйте личные данные.
                </p>
            </div>
        </div>
    </section>

    <section class="flat-spacing">
        <div class="container">

            @if (session('success'))
                <div class="alert alert-success mb-20">{{ session('success') }}</div>
            @endif

            @if ($errors->any())
                <div class="alert alert-danger mb-20">
                    @foreach ($errors->all() as $error)
                        <div>{{ $error }}</div>
                    @endforeach
                </div>
            @endif

            @if($canUseStaffWorkspace)
            <section class="account-workspace-access" aria-label="Рабочий B2B-режим">
                <div><small>{{ $user->isAdmin() ? 'Администратор' : 'Менеджер CRM' }}</small><h4>B2B · подбор и заявки</h4><p>{{ $user->isAdmin() ? 'Розница, входные цены, поставщики, остатки и маржа — в одном рабочем каталоге.' : 'Рабочий каталог для больших заявок и подбора товаров клиенту.' }} Подборы сохраняются в вашем аккаунте.</p></div>
                <div class="account-workspace-actions"><a class="tf-btn btn-primary" href="{{ route('b2b.workspace') }}">Открыть B2B-подбор →</a><a class="tf-btn btn-stroke" href="{{ route('selections.index') }}">Мои заявки</a></div>
            </section>
            @endif
            <div class="row">

                {{-- ===== САЙДБАР ===== --}}
                <div class="col-lg-4 col-xl-3">
                    <div class="sidebar-account-wrap sidebar-content-wrap sticky-top d-lg-block d-none">

                        {{-- Инфо о пользователе --}}
                        <div class="d-flex align-items-center gap-16 mb-16 px-8 pt-8">
                            <div class="tf-account-avatar">
                                {{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}
                            </div>
                            <div>
                                <h6 class="mb-2 fw-semibold">{{ $user->name }}</h6>
                                <p class="text-caption-01 cl-text-2 mb-0">{{ $user->email }}</p>
                                @if ($user->phone)
                                    <p class="text-caption-01 cl-text-2 mb-0">{{ $user->phone }}</p>
                                @endif
                            </div>
                        </div>

                        <div class="br-line mb-8"></div>

                        <div class="my-account-nav">
                            @if ($user->is_active && $user->isManager())
                            <a href="{{ url('/admin') }}" class="link-account account-admin-link">
                                <i class="icon icon-SquaresFour"></i>
                                <span class="text h6 fw-medium">Админ-панель</span>
                            </a>
                            @endif
                            @if ($installerProfile)
                            <a href="{{ route('account.installer-profile') }}" class="link-account">
                                <i class="icon icon-Wrench"></i>
                                <span class="text h6 fw-medium">Кабинет монтажника</span>
                            </a>
                            @endif
                            <a href="{{ route('selections.index') }}" class="link-account"><i class="icon icon-Handbag"></i><span class="text h6 fw-medium">Мои заявки</span></a>
                            <a href="{{ route('account.offers.index') }}" class="link-account"><i class="icon icon-Files"></i><span class="text h6 fw-medium">Мои КП</span></a>
                            <a href="#" class="link-account {{ session('open_tab', 'orders') === 'orders' && !$errors->any() ? 'active' : '' }}"
                                data-tab="orders" onclick="showAccountTab('orders'); return false;">
                                <i class="icon icon-Package"></i>
                                <span class="text h6 fw-medium">Мои заказы</span>
                            </a>
                            <a href="#" class="link-account"
                                data-tab="profile" onclick="showAccountTab('profile'); return false;">
                                <i class="icon icon-User"></i>
                                <span class="text h6 fw-medium">Профиль</span>
                            </a>
                            <a href="#" class="link-account"
                                data-tab="security" onclick="showAccountTab('security'); return false;">
                                <i class="icon icon-ShieldCheck"></i>
                                <span class="text h6 fw-medium">Безопасность</span>
                            </a>
                            <a href="#" class="link-account"
                                data-tab="b2b" onclick="showAccountTab('b2b'); return false;">
                                <i class="icon icon-GearSix"></i>
                                <span class="text h6 fw-medium">
                                    {{ $isPartnerView ? 'Партнёрские цены' : ($user->isRetailClient() ? 'Спецусловия' : 'B2B-доступ') }}
                                </span>
                            </a>
                            <a href="/wishlist" class="link-account">
                                <i class="icon icon-HeartStraight"></i>
                                <span class="text h6 fw-medium">Избранное</span>
                            </a>
                            <form action="/logout" method="POST" class="m-0">
                                @csrf
                                <button type="submit" class="link-account w-100 text-start border-0 bg-transparent">
                                    <i class="icon icon-SignOut"></i>
                                    <span class="text h6 fw-medium">Выйти</span>
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                {{-- ===== КОНТЕНТ ===== --}}
                <div class="col-lg-8 ms-auto">
                    <div class="my-account-content">

                        {{-- ЗАКАЗЫ --}}
                        <div id="account-tab-orders" class="account-tab">
                            <h4 class="account-title">Мои заказы</h4>

                            @php
                                // Правильные статусы из Order::STATUSES
                                $orderStatusMap = [
                                    'new'        => ['label' => 'Заказ получен',        'class' => 'stt-pending'],
                                    'checking'   => ['label' => 'Проверяем наличие',    'class' => 'stt-pending'],
                                    'confirmed'  => ['label' => 'Наличие подтверждено', 'class' => 'stt-processing'],
                                    'processing' => ['label' => 'Заказ исполняется',    'class' => 'stt-processing'],
                                    'shipped'    => ['label' => 'Передан в доставку',   'class' => 'stt-processing'],
                                    'delivered'  => ['label' => 'Доставлен',    'class' => 'stt-completed'],
                                    'cancelled'  => ['label' => 'Отменён',      'class' => 'stt-cancelled'],
                                ];
                                $paymentLabels = [
                                    'cash'    => 'Наличными',
                                    'card'    => 'Картой',
                                    'invoice' => 'По счёту',
                                ];
                            @endphp

                            @if ($linkedGuestOrders !== [])
                                <p class="mb-3" role="status">Добавлены в кабинет {{ implode(', ', $linkedGuestOrders) }}.</p>
                            @endif
                            <a class="tf-btn btn-white btn-stroke mb-3" href="{{ route('customer-returns.index') }}">Возврат по номеру заказа и телефону</a>
                            @if ($orders->count() > 0)
                                <div class="account-orders-list">
                                    @foreach ($orders as $order)
                                        @php
                                            $st = $orderStatusMap[$order->status] ?? ['label' => $order->status, 'class' => ''];
                                            $st['label'] = $order->customerStatusLabel();
                                            $canOpen = $order->customerCanViewDetails();
                                            $canPayOnline = in_array($order->id, $webpayPayableOrderIds, true);
                                        @endphp
                                        <article class="account-order-card">
                                            <div class="account-order-card__head">
                                                <div>
                                                    <p class="account-order-card__number mb-0">{{ $order->number }}</p>
                                                    <p class="text-caption-01 cl-text-3 mb-0">от {{ $order->created_at?->format('d.m.Y') }}</p>
                                                </div>
                                                <div class="tb-order_status text-label {{ $st['class'] }}">{{ $st['label'] }}</div>
                                            </div>

                                            <div class="account-order-card__body">
                                                <div class="account-order-card__products">
                                                    @forelse ($order->items->take(2) as $item)
                                                        <p class="account-order-card__product mb-0">
                                                            {{ Str::limit($item->product_name ?? 'Товар удалён', 62) }}
                                                            <span>{{ $item->quantity }} шт. × {{ number_format($item->price, 2, '.', ' ') }} BYN</span>
                                                            <small>{{ $order->customerItemFulfillment($item) }}</small>
                                                        </p>
                                                    @empty
                                                        <span class="cl-text-3">Товары не указаны</span>
                                                    @endforelse
                                                    @if ($order->items->count() > 2)
                                                        <p class="text-caption-01 cl-text-3 mb-0">+ ещё {{ $order->items->count() - 2 }} поз.</p>
                                                    @endif
                                                </div>

                                                <div class="account-order-card__summary">
                                                    <strong>{{ number_format($order->total ?? 0, 2, '.', ' ') }} BYN</strong>
                                                    <span>{{ $order->paymentStatusLabel() }}</span>
                                                </div>

                                                <div class="account-order-card__action">
                                                    @if ($canOpen)
                                                        <a href="{{ route('account.orders.show', $order) }}" class="tf-btn animate-btn account-order-card__button">
                                                            {{ $canPayOnline ? 'Открыть и оплатить' : 'Открыть заказ' }}
                                                            <i class="icon icon-CaretRight"></i>
                                                        </a>
                                                        @if ($canPayOnline)
                                                            <small>Оплата картой через WEBPAY</small>
                                                        @else
                                                            <small>{{ $paymentLabels[$order->payment_type] ?? $order->payment_type }}</small>
                                                        @endif
                                                    @else
                                                        <span class="account-order-card__waiting">После проверки наличия здесь появится кнопка заказа</span>
                                                    @endif
                                                </div>
                                            </div>
                                        </article>
                                    @endforeach
                                </div>

                                @if ($orders->hasPages())
                                    <div class="mt-24">{{ $orders->links() }}</div>
                                @endif

                            @else
                                <div class="text-center py-60">
                                    <i class="icon icon-Package fs-48 cl-text-3 mb-16"></i>
                                    <h5 class="mb-8">Заказов пока нет</h5>
                                    <p class="text-body-1 cl-text-2 mb-24">
                                        Самое время выбрать котёл, камин или оборудование для отопления.
                                    </p>
                                    <a href="/catalog" class="tf-btn animate-btn">Перейти в каталог</a>
                                </div>
                            @endif
                        </div>

                        {{-- ПРОФИЛЬ --}}
                        <div id="account-tab-profile" class="account-tab">
                            <h4 class="account-title">Профиль</h4>
                            <div class="account-my_address setting">
                                <form action="/account/profile" method="POST" class="form-setting">
                                    @csrf
                                    @method('PUT')
                                    <div class="form-content">
                                        <div class="tf-grid-layout sm-col-2">
                                            <fieldset class="tf-field">
                                                <label class="tf-lable fw-medium">
                                                    Имя <span class="text-primary">*</span>
                                                </label>
                                                <input type="text" name="name"
                                                    value="{{ old('name', $user->name) }}" required>
                                            </fieldset>
                                            <fieldset class="tf-field">
                                                <label class="tf-lable fw-medium">Email</label>
                                                <input type="email" value="{{ $user->email }}" disabled>
                                            </fieldset>
                                        </div>
                                        <div class="tf-grid-layout sm-col-2">
                                            <fieldset class="tf-field">
                                                <label class="tf-lable fw-medium">Телефон</label>
                                                <input type="tel" name="phone"
                                                    value="{{ old('phone', $user->phone) }}"
                                                    placeholder="+375 (29) 000-00-00">
                                            </fieldset>
                                            <fieldset class="tf-field">
                                                <label class="tf-lable fw-medium">Тип аккаунта</label>
                                                <input type="text" value="{{ $clientTypeLabel }}" disabled>
                                            </fieldset>
                                        </div>
                                    </div>
                                    <div class="btn-submit">
                                        <button type="submit" class="tf-btn animate-btn">
                                            Сохранить изменения
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>

                        {{-- БЕЗОПАСНОСТЬ --}}
                        <div id="account-tab-security" class="account-tab">
                            <h4 class="account-title">Безопасность</h4>
                            <div class="account-my_address setting">
                                <p class="mb-12 h6 fw-medium">Изменение пароля</p>
                                <form action="/account/password" method="POST" class="form-setting">
                                    @csrf
                                    @method('PUT')
                                    <div class="form-content">
                                        <fieldset class="tf-field password-wrapper">
                                            <label class="tf-lable fw-medium">
                                                Текущий пароль <span class="text-primary">*</span>
                                            </label>
                                            <div class="password-wrapper w-100">
                                                <button type="button" class="toggle-pass icon-EyeSlash fs-20 cl-text-3" aria-label="Показать пароль" aria-pressed="false"></button>
                                                <input class="password-field" type="password"
                                                    name="current_password" required>
                                            </div>
                                        </fieldset>
                                        <fieldset class="tf-field password-wrapper">
                                            <label class="tf-lable fw-medium">
                                                Новый пароль <span class="text-primary">*</span>
                                            </label>
                                            <div class="password-wrapper w-100">
                                                <button type="button" class="toggle-pass icon-EyeSlash fs-20 cl-text-3" aria-label="Показать пароль" aria-pressed="false"></button>
                                                <input class="password-field" type="password"
                                                    name="password" required>
                                            </div>
                                        </fieldset>
                                        <fieldset class="tf-field password-wrapper">
                                            <label class="tf-lable fw-medium">
                                                Повторите пароль <span class="text-primary">*</span>
                                            </label>
                                            <div class="password-wrapper w-100">
                                                <button type="button" class="toggle-pass icon-EyeSlash fs-20 cl-text-3" aria-label="Показать пароль" aria-pressed="false"></button>
                                                <input class="password-field" type="password"
                                                    name="password_confirmation" required>
                                            </div>
                                        </fieldset>
                                    </div>
                                    <div class="btn-submit">
                                        <button type="submit" class="tf-btn animate-btn">
                                            Изменить пароль
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>

                        {{-- СПЕЦУСЛОВИЯ B2B --}}
                        @if (! $isPartnerView)
                            <div id="account-tab-b2b" class="account-tab">
                                <h4 class="account-title">Специальные условия</h4>
                                <div class="account-my_address setting">
                                    <p class="cl-text-2 mb-20">
                                        Закупаете оптом или занимаетесь монтажом? Оставьте заявку — откроем персональные цены.
                                    </p>

                                    <div class="b2b-choice mb-24">
                                        <label class="b2b-choice-card" id="card-wholesale">
                                            <input type="radio" name="b2b_pick" value="wholesale"
                                                class="b2b-pick-radio" style="display:none" checked>
                                            <span class="b2b-choice-icon">🏪</span>
                                            <div>
                                                <p class="fw-semibold mb-2">Оптовик</p>
                                                <p class="text-caption-01 cl-text-2 mb-0">
                                                    Закупаю оборудование для перепродажи или крупных объектов
                                                </p>
                                            </div>
                                        </label>
                                        <label class="b2b-choice-card" id="card-installer">
                                            <input type="radio" name="b2b_pick" value="installer"
                                                class="b2b-pick-radio" style="display:none">
                                            <span class="b2b-choice-icon">🔧</span>
                                            <div>
                                                <p class="fw-semibold mb-2">Монтажник</p>
                                                <p class="text-caption-01 cl-text-2 mb-0">
                                                    Устанавливаю оборудование у клиентов
                                                </p>
                                            </div>
                                        </label>
                                    </div>

                                    <form action="/account/b2b-request" method="POST" class="form-setting">
                                        @csrf
                                        <input type="hidden" name="client_type" id="b2b-client-type"
                                            value="{{ old('client_type', 'wholesale') }}">
                                        <div class="form-content">
                                            <div class="tf-grid-layout sm-col-2">
                                                <fieldset class="tf-field">
                                                    <label class="tf-lable fw-medium">
                                                        Компания / ФИО ИП <span class="text-primary">*</span>
                                                    </label>
                                                    <input type="text" name="company_name"
                                                        value="{{ old('company_name', $user->company_name) }}"
                                                        placeholder="ООО Теплосервис" required>
                                                </fieldset>
                                                <fieldset class="tf-field">
                                                    <label class="tf-lable fw-medium">УНП / ИНН</label>
                                                    <input type="text" name="company_inn"
                                                        value="{{ old('company_inn', $user->company_inn) }}"
                                                        placeholder="100000000">
                                                </fieldset>
                                            </div>
                                            <fieldset class="tf-field">
                                                <label class="tf-lable fw-medium">Комментарий</label>
                                                <textarea name="b2b_comment" rows="3"
                                                    placeholder="Объёмы закупок, регион работы...">{{ old('b2b_comment') }}</textarea>
                                            </fieldset>
                                        </div>
                                        <div class="request-note mt-16">
                                            <p class="text-caption-01 cl-text-2 mb-0">
                                                После проверки администратор откроет специальные цены. Обычно 1 рабочий день.
                                            </p>
                                        </div>
                                        <div class="btn-submit">
                                            <button type="submit" class="tf-btn animate-btn">
                                                Отправить заявку
                                            </button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        @else
                            <div id="account-tab-b2b" class="account-tab">
                                <h4 class="account-title">B2B-доступ</h4>
                                <div class="account-my_address setting">
                                    @if ($user->isB2B() || $isB2bPreview)
                                        @if ($isB2bPreview)
                                            <div class="alert alert-warning mb-16">
                                                Предпросмотр кабинета одобренного B2B-партнёра
                                            </div>
                                        @endif
                                        <div class="b2b-access-hero mb-24">
                                            <span class="b2b-access-hero__mark">B2B</span>
                                            <div>
                                                <h5 class="mb-4">Партнёрские цены активны</h5>
                                                <p class="mb-0">
                                                    Поставщик: {{ $b2bPartnerNames->join(', ') ?: 'не указан' }} · фактический остаток склада
                                                </p>
                                            </div>
                                        </div>
                                        <p class="cl-text-2 mb-20">
                                            Тип: {{ $b2bClient?->serviceModeLabel() ?: $user->client_type_label }} · Компания: {{ $b2bClient?->company_name ?: $user->company_name ?: 'не указана' }}
                                        </p>

                                        <div class="b2b-access-actions mb-24">
                                            @if (! $isB2bPreview)
                                                <a href="{{ route('b2b.cabinet') }}" class="tf-btn">
                                                    <i class="icon icon-User"></i> Кабинет партнёра
                                                </a>
                                            @endif
                                            @if($b2bCanCatalog || $isB2bPreview)
                                                <a href="{{ route('b2b.catalog', $isB2bPreview ? ['b2b-preview' => 1] : []) }}" class="tf-btn btn-primary">
                                                    <i class="icon icon-SquaresFour"></i> Оптовый каталог
                                                </a>
                                            @endif
                                        </div>

                                        @if ($b2bCatalogGroups->isNotEmpty())
                                            @php($topGroups = $b2bCatalogGroups->sortByDesc('count')->take(8))
                                            <p class="text-caption-01 cl-text-3 mb-10">Больше всего в наличии</p>
                                            <div class="b2b-group-chips mb-16">
                                                @foreach ($topGroups as $group)
                                                    <a href="{{ route('b2b.catalog', array_filter(['category' => $group['id'], 'b2b-preview' => $isB2bPreview ? 1 : null])) }}">
                                                        {{ $group['name'] }} <b>{{ $group['count'] }}</b>
                                                    </a>
                                                @endforeach
                                            </div>
                                            @if($b2bCanCatalog || $isB2bPreview)
                                                <a href="{{ route('b2b.catalog', $isB2bPreview ? ['b2b-preview' => 1] : []) }}" class="b2b-all-goods-link">
                                                    Все {{ $b2bCatalogGroups->sum('count') }} товаров в {{ $b2bCatalogGroups->count() }} группах — в оптовом каталоге →
                                                </a>
                                            @endif
                                        @else
                                            <div class="alert alert-warning mb-0">
                                                Сейчас нет сопоставленных товаров с положительным остатком.
                                            </div>
                                        @endif
                                    @else
                                        <div class="alert alert-warning mb-16">
                                            Заявка на B2B-доступ находится на проверке.
                                        </div>
                                        <p class="cl-text-2 mb-0">
                                            После одобрения в каталоге появятся ваши оптовые цены и остатки склада.
                                        </p>
                                    @endif
                                </div>
                            </div>
                        @endif

                    </div>
                </div>

            </div>
        </div>
    </section>

</main>

{{-- Мобильный сайдбар --}}
<div class="offcanvas offcanvas-start" id="mbSidebar">
    <div class="canvas-wrapper">
        <div class="canvas-header">
            <div class="d-flex align-items-center gap-16 mb-16">
                <div class="tf-account-avatar">
                    {{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}
                </div>
                <div>
                    <h6 class="mb-2 fw-semibold">{{ $user->name }}</h6>
                    <p class="text-caption-01 cl-text-2 mb-0">{{ $user->email }}</p>
                </div>
            </div>
        </div>
        <div class="canvas-body">
            <div class="my-account-nav">
                @if ($user->is_active && $user->isManager())
                <a href="{{ url('/admin') }}" class="link-account account-admin-link">
                    <i class="icon icon-SquaresFour"></i>
                    <span class="text h6 fw-medium">Админ-панель</span>
                </a>
                @endif
                @if ($installerProfile)
                <a href="{{ route('account.installer-profile') }}" class="link-account">
                    <i class="icon icon-Wrench"></i>
                    <span class="text h6 fw-medium">Кабинет монтажника</span>
                </a>
                @endif
                <a href="{{ route('selections.index') }}" class="link-account"><i class="icon icon-Handbag"></i><span class="text h6 fw-medium">Мои заявки</span></a>
                <a href="{{ route('account.offers.index') }}" class="link-account"><i class="icon icon-Files"></i><span class="text h6 fw-medium">Мои КП</span></a>
                <a href="#" class="link-account" data-tab="orders"
                    onclick="showAccountTab('orders'); bootstrap.Offcanvas.getInstance(document.getElementById('mbSidebar')).hide(); return false;">
                    <i class="icon icon-Package"></i>
                    <span class="text h6 fw-medium">Мои заказы</span>
                </a>
                <a href="#" class="link-account" data-tab="profile"
                    onclick="showAccountTab('profile'); bootstrap.Offcanvas.getInstance(document.getElementById('mbSidebar')).hide(); return false;">
                    <i class="icon icon-User"></i>
                    <span class="text h6 fw-medium">Профиль</span>
                </a>
                <a href="#" class="link-account" data-tab="security"
                    onclick="showAccountTab('security'); bootstrap.Offcanvas.getInstance(document.getElementById('mbSidebar')).hide(); return false;">
                    <i class="icon icon-ShieldCheck"></i>
                    <span class="text h6 fw-medium">Безопасность</span>
                </a>
                <a href="#" class="link-account" data-tab="b2b"
                    onclick="showAccountTab('b2b'); bootstrap.Offcanvas.getInstance(document.getElementById('mbSidebar')).hide(); return false;">
                    <i class="icon icon-GearSix"></i>
                    <span class="text h6 fw-medium">
                        {{ $isPartnerView ? 'Партнёрские цены' : ($user->isRetailClient() ? 'Спецусловия' : 'B2B-доступ') }}
                    </span>
                </a>
                <a href="/wishlist" class="link-account">
                    <i class="icon icon-HeartStraight"></i>
                    <span class="text h6 fw-medium">Избранное</span>
                </a>
                <form action="/logout" method="POST" class="m-0">
                    @csrf
                    <button type="submit" class="link-account w-100 text-start border-0 bg-transparent">
                        <i class="icon icon-SignOut"></i>
                        <span class="text h6 fw-medium">Выйти</span>
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

@push('styles')
<style>
.tf-account-avatar {
    width: 48px; height: 48px; border-radius: 50%;
    background: #111; color: #fff;
    display: flex; align-items: center; justify-content: center;
    font-size: 20px; font-weight: 700; flex-shrink: 0;
}
.account-tab { display: none; }
.account-tab.active { display: block; }

.b2b-choice { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.b2b-choice-card {
    display: flex; align-items: flex-start; gap: 14px;
    padding: 16px; border: 2px solid #e8e8e8; border-radius: 10px;
    cursor: pointer; transition: .2s;
}
.b2b-choice-card:hover { border-color: #999; }
.b2b-choice-card.selected { border-color: #111; background: #f9f9f9; }
.b2b-choice-icon { font-size: 26px; flex-shrink: 0; }
.request-note {
    background: #fafafa; border: 1px solid #eee;
    border-radius: 10px; padding: 14px 16px;
}
.b2b-access-hero {
    display: flex; align-items: center; gap: 16px;
    padding: 20px; border-radius: 14px;
    background: linear-gradient(135deg, #111 0%, #2a2a2a 100%); color: #fff;
}
.b2b-access-hero__mark {
    display: inline-flex; align-items: center; justify-content: center;
    min-width: 58px; height: 42px; padding: 0 12px; border-radius: 9px;
    background: #f4c430; color: #111; font-weight: 800; letter-spacing: .08em;
}
.b2b-access-hero p { color: rgba(255,255,255,.74); }
.b2b-groups-count {
    white-space: nowrap; padding: 6px 10px; border-radius: 999px;
    background: #f4f4f4; color: #555; font-size: 12px; font-weight: 600;
}
.b2b-access-actions { display: flex; flex-wrap: wrap; gap: 10px; }
.b2b-access-actions .tf-btn { margin: 0; }
.b2b-group-chips { display: flex; flex-wrap: wrap; gap: 8px; }
.b2b-group-chips a {
    display: inline-flex; align-items: center; gap: 8px; padding: 7px 12px;
    border: 1px solid #e6e6e6; border-radius: 999px; color: #111; font-size: 13px; transition: .2s;
}
.b2b-group-chips a:hover { border-color: #111; }
.b2b-group-chips b { padding: 1px 7px; border-radius: 999px; background: #f2f2f2; color: #555; font-size: 11px; }
.b2b-all-goods-link { color: #d94045; font-weight: 600; font-size: 14px; }
.b2b-catalog-groups { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
.b2b-catalog-group {
    display: flex; align-items: center; justify-content: space-between; gap: 12px;
    padding: 15px 16px; border: 1px solid #e6e6e6; border-radius: 12px;
    color: #111; transition: .2s;
}
.b2b-catalog-group:hover { border-color: #111; transform: translateY(-1px); }
.b2b-catalog-group strong, .b2b-catalog-group small { display: block; }
.b2b-catalog-group small { margin-top: 3px; color: #777; }
.tb-order_status.stt-pending    { background: #fef9c3; color: #854d0e; }
.tb-order_status.stt-processing { background: #dbeafe; color: #1e40af; }
.tb-order_status.stt-completed  { background: #dcfce7; color: #166534; }
.tb-order_status.stt-cancelled  { background: #fee2e2; color: #991b1b; }
.account-orders-list { display: grid; gap: 14px; min-width: 0; }
.account-order-card {
    min-width: 0; padding: 20px; border: 1px solid #e7e7e7; border-radius: 14px;
    background: #fff;
}
.account-order-card__head,
.account-order-card__body { display: flex; align-items: flex-start; gap: 20px; }
.account-order-card__head { justify-content: space-between; padding-bottom: 14px; border-bottom: 1px solid #eee; }
.account-order-card__body { align-items: center; padding-top: 16px; }
.account-order-card__number { color: #111; font-weight: 700; white-space: nowrap; }
.account-order-card__products { flex: 1 1 auto; min-width: 0; }
.account-order-card__product { color: #111; font-weight: 600; line-height: 1.45; overflow-wrap: anywhere; }
.account-order-card__product + .account-order-card__product { margin-top: 8px !important; }
.account-order-card__product span { display: block; margin-top: 2px; color: #777; font-size: 12px; font-weight: 400; }
.account-order-card__summary { flex: 0 0 132px; }
.account-order-card__summary strong,
.account-order-card__summary span { display: block; }
.account-order-card__summary strong { white-space: nowrap; }
.account-order-card__summary span { margin-top: 4px; color: #777; font-size: 12px; }
.account-order-card__action { flex: 0 0 205px; text-align: center; }
.account-order-card__button { width: 100%; justify-content: center; gap: 8px; white-space: nowrap; }
.account-order-card__action small { display: block; margin-top: 7px; color: #777; }
.account-order-card__waiting { display: block; color: #777; font-size: 12px; line-height: 1.4; }
.account-my_address textarea {
    width: 100%; border: 1px solid #e0e0e0; border-radius: 8px;
    padding: 10px 14px; font-size: 14px; resize: vertical; min-height: 100px;
}
@media (max-width: 575px) {
    .b2b-choice { grid-template-columns: 1fr; }
    .b2b-catalog-groups { grid-template-columns: 1fr; }
}
@media (max-width: 991px) {
    .account-order-card__body { align-items: stretch; flex-wrap: wrap; }
    .account-order-card__products { flex-basis: 100%; }
    .account-order-card__summary { flex: 1 1 auto; }
    .account-order-card__action { flex: 0 1 220px; }
}
@media (max-width: 575px) {
    .account-order-card { padding: 16px; }
    .account-order-card__head { gap: 10px; }
    .account-order-card__body { display: grid; gap: 14px; }
    .account-order-card__summary,
    .account-order-card__action { width: 100%; }
}
</style>
@endpush

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    // B2B: переключение карточек
    const radios = document.querySelectorAll('.b2b-pick-radio');
    const hidden = document.getElementById('b2b-client-type');
    function syncCards() {
        radios.forEach(function (r) {
            const card = r.closest('.b2b-choice-card');
            if (card) card.classList.toggle('selected', r.checked);
            if (r.checked && hidden) hidden.value = r.value;
        });
    }
    radios.forEach(r => r.addEventListener('change', syncCards));
    document.querySelectorAll('.b2b-choice-card').forEach(function (card) {
        card.addEventListener('click', function () {
            const radio = this.querySelector('.b2b-pick-radio');
            if (radio) { radio.checked = true; syncCards(); }
        });
    });
    syncCards();

    // Открываем нужный таб
    @if ($errors->has('current_password'))
        showAccountTab('security');
    @elseif ($errors->has('company_name') || $errors->has('company_inn') || $errors->has('b2b_comment'))
        showAccountTab('b2b');
    @elseif ($errors->any())
        showAccountTab('profile');
    @elseif (session('open_tab'))
        showAccountTab('{{ session("open_tab") }}');
    @else
        showAccountTab(localStorage.getItem('account_tab') || 'orders');
    @endif
});

function showAccountTab(tabName) {
    document.querySelectorAll('.account-tab').forEach(t => t.classList.remove('active'));
    document.querySelectorAll('.link-account[data-tab]').forEach(a => a.classList.remove('active'));

    var tab = document.getElementById('account-tab-' + tabName);
    if (tab) tab.classList.add('active');

    document.querySelectorAll('.link-account[data-tab="' + tabName + '"]').forEach(a => a.classList.add('active'));
    localStorage.setItem('account_tab', tabName);
}
</script>
@endpush

@endsection
