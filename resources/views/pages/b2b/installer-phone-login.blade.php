@extends('layouts.amerce')

@section('title', 'Вход монтажника по телефону — KOTLOV.BY')

@section('content')
<main class="b2b-invite-page">
    <section class="b2b-invite-card">
        <h1>Вход монтажника по телефону</h1>
        @if($pending)
            <p>Если номер привязан к активному кабинету монтажника, на него придёт SMS с кодом.</p>
            <form method="POST" action="{{ route('b2b.installer-phone.confirm') }}" class="b2b-invite-form">
                @csrf
                <label>
                    <span>Код из SMS</span>
                    <input type="text" name="phone_code" autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required>
                </label>
                <button type="submit">Войти и заполнить профиль</button>
            </form>
        @endif
        <form method="POST" action="{{ route('b2b.installer-phone.send') }}" class="b2b-invite-form">
            @csrf
            <label>
                <span>Номер телефона из заявки</span>
                <input type="tel" name="phone" autocomplete="tel" value="{{ old('phone', $pending['phone'] ?? '') }}" placeholder="+375 (29) 123-45-67" maxlength="30" required>
            </label>
            <button type="submit">{{ $pending ? 'Запросить код снова' : 'Получить SMS-код' }}</button>
            <small><a href="{{ route('login') }}">Войти по e-mail</a></small>
        </form>
        @if($errors->any())
            <div class="b2b-invite-errors" role="alert">
                @foreach($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif
    </section>
</main>
@include('pages.b2b.partials.invite-styles')
@endsection
