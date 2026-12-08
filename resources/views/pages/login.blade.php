@extends('layouts.amerce')

@section('content')
@php($registrationFailed = old('_form') === 'register' && $errors->any())
<main id="wrapper">

    <section class="flat-spacing">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-xl-5 col-lg-6 col-md-8">

                    {{-- Логотип / заголовок --}}
                    <div class="text-center mb-32">
                        <a href="/" class="d-inline-block mb-16">
                            <img src="{{ asset('img/logo-kotlov.png') }}" alt="KOTLOV.BY" height="36" class="login-logo">
                        </a>
                        <p class="text-body-1 cl-text-2">Маркетплейс отопительного оборудования</p>
                    </div>

                    {{-- Flash --}}
                    @if (session('success'))
                        <div class="kotlov-alert kotlov-alert-success mb-20">
                            <i class="icon icon-CheckCircle"></i> {{ session('success') }}
                        </div>
                    @endif

                    {{-- Табы --}}
                    <div class="login-card">

                        <div class="login-tabs" role="tablist" aria-label="Вход и регистрация">
                            <button @class(['login-tab-btn', 'active' => ! $registrationFailed]) type="button" role="tab" id="login-tab" aria-controls="tab-login" aria-selected="{{ $registrationFailed ? 'false' : 'true' }}" tabindex="{{ $registrationFailed ? '-1' : '0' }}" data-target="tab-login">Войти</button>
                            <button @class(['login-tab-btn', 'active' => $registrationFailed]) type="button" role="tab" id="register-tab" aria-controls="tab-register" aria-selected="{{ $registrationFailed ? 'true' : 'false' }}" tabindex="{{ $registrationFailed ? '0' : '-1' }}" data-target="tab-register">Регистрация</button>
                        </div>

                        {{-- ===== ТАБ ВХОД ===== --}}
                        <div id="tab-login" @class(['login-tab-content', 'active' => ! $registrationFailed]) role="tabpanel" aria-labelledby="login-tab">

                            @if ($errors->any() && old('_form') === 'login')
                                <div class="kotlov-alert kotlov-alert-error mb-16">
                                    @foreach ($errors->all() as $error)
                                        <p class="mb-0"><i class="icon icon-Warning"></i> {{ $error }}</p>
                                    @endforeach
                                </div>
                            @endif

                            <form action="/login" method="POST" class="form-log">
                                @csrf
                                <input type="hidden" name="_form" value="login">

                                <div class="form-content">
                                    <fieldset class="tf-field">
                                        <label for="login-email" class="tf-lable fw-medium">
                                            Email <span class="text-primary">*</span>
                                        </label>
                                        <input type="email" id="login-email" name="email"
                                            value="{{ old('email') }}"
                                            placeholder="Ваш email"
                                            required autocomplete="username">
                                    </fieldset>

                                    <fieldset class="tf-field">
                                        <label for="login-password" class="tf-lable fw-medium">
                                            Пароль <span class="text-primary">*</span>
                                        </label>
                                        <div class="password-wrapper w-100">
                                            <button type="button" class="toggle-pass icon-EyeSlash fs-20 cl-text-3" aria-label="Показать пароль" aria-pressed="false"></button>
                                            <input class="password-field" type="password"
                                                id="login-password" name="password"
                                                placeholder="Ваш пароль" autocomplete="current-password" required>
                                        </div>
                                    </fieldset>

                                    <fieldset class="field-bottom">
                                        <div class="checkbox-wrap">
                                            <input class="tf-check style-2" type="checkbox"
                                                name="remember" id="remember-page">
                                            <label for="remember-page">Запомнить меня</label>
                                        </div>
                                        <a href="#modalForgot" data-bs-toggle="modal"
                                            class="link text-decoration-underline">
                                            <span class="text-caption-01 fw-semibold">Забыли пароль?</span>
                                        </a>
                                    </fieldset>
                                </div>

                                <div class="group-action">
                                    <button type="submit" class="tf-btn animate-btn w-100">Войти</button>
                                    <a href="{{ route('b2b.installer-phone') }}" class="link">Вход монтажника по SMS</a>
                                </div>
                            </form>
                        </div>

                        {{-- ===== ТАБ РЕГИСТРАЦИЯ ===== --}}
                        <div id="tab-register" @class(['login-tab-content', 'active' => $registrationFailed]) role="tabpanel" aria-labelledby="register-tab">

                            @if ($registrationFailed)
                                <div class="kotlov-alert kotlov-alert-error mb-16" role="alert">
                                    @foreach ($errors->all() as $error)
                                        <p class="mb-0"><i class="icon icon-Warning"></i> {{ $error }}</p>
                                    @endforeach
                                </div>
                            @endif

                            <form action="/register" method="POST" class="form-log">
                                @csrf
                                <input type="hidden" name="_form" value="register">
                                <input type="text" name="website" value="" style="display:none" tabindex="-1" autocomplete="off">

                                @include('partials.registration-fields', ['prefix' => 'page-register'])

                                <div class="checkbox-wrap">
                                    <input class="tf-check flex-shrink-0" type="checkbox"
                                        id="reg-subscribe" name="subscribe" value="1"
                                        @checked(old('_form') === 'register' ? old('subscribe', false) : true)>
                                    <label for="reg-subscribe">
                                        Подписаться на новости и акции KOTLOV.BY
                                    </label>
                                </div>

                                <div class="group-action">
                                    <button type="submit" class="tf-btn animate-btn w-100">
                                        Создать аккаунт
                                    </button>
                                </div>
                            </form>
                        </div>

                    </div>
                    {{-- /login-card --}}

                    <p class="text-center text-caption-01 cl-text-3 mt-20">
                        Продолжая, вы соглашаетесь с
                        <a href="/privacy" class="link text-decoration-underline">политикой конфиденциальности</a>
                    </p>

                </div>
            </div>
        </div>
    </section>

</main>

@push('styles')
<style>
.login-card {
    background: #fff;
    border: 1px solid #e8e8e8;
    border-radius: 16px;
    overflow: hidden;
}

.login-tabs {
    display: grid;
    grid-template-columns: 1fr 1fr;
    border-bottom: 1px solid #e8e8e8;
}

.login-tab-btn {
    padding: 16px;
    background: #fafafa;
    border: none;
    font-size: 15px;
    font-weight: 600;
    color: #999;
    cursor: pointer;
    transition: .2s;
}

.login-tab-btn:first-child {
    border-right: 1px solid #e8e8e8;
}

.login-tab-btn.active {
    background: #fff;
    color: #111;
}

.login-tab-content {
    display: none;
    padding: 28px;
}

.login-tab-content.active {
    display: block;
}

.kotlov-alert {
    padding: 12px 16px;
    border-radius: 8px;
    font-size: 14px;
}
.kotlov-alert-success { background: #f0fdf4; border: 1px solid #86efac; color: #166534; }
.kotlov-alert-error   { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; }

.mb-32 { margin-bottom: 32px; }

/* Shared dark logo on the light login card. */
.login-logo {
    width: 180px;
    height: auto;
    max-width: 100%;
}
</style>
@endpush

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const btns    = document.querySelectorAll('.login-tab-btn');
    const contents = document.querySelectorAll('.login-tab-content');

    function showTab(target) {
        btns.forEach(function (button) {
            const selected = button.dataset.target === target;
            button.classList.toggle('active', selected);
            button.setAttribute('aria-selected', String(selected));
            button.tabIndex = selected ? 0 : -1;
        });
        contents.forEach(c => c.classList.remove('active'));

        document.querySelector('[data-target="' + target + '"]').classList.add('active');
        document.getElementById(target).classList.add('active');
    }

    btns.forEach(function (btn) {
        btn.addEventListener('click', function () {
            showTab(this.dataset.target);
        });
        btn.addEventListener('keydown', function (event) {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            const index = Array.from(btns).indexOf(this);
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? btns.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + btns.length) % btns.length;
            showTab(btns[next].dataset.target);
            btns[next].focus();
        });
    });

});
</script>
@endpush

@endsection
