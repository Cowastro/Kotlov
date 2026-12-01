@extends('layouts.amerce')

@section('title', 'Заявка на возврат — KOTLOV')

@push('styles')
    <link rel="stylesheet" href="{{ asset('assets/css/customer-return.css') }}?v={{ filemtime(public_path('assets/css/customer-return.css')) }}">
@endpush

@section('content')
<main class="return-order return-order--guest">
    <div class="return-order__wrap">
        <header class="return-order__hero">
            <h1 id="order-return-heading">Возврат через Европочту</h1>
            @include('pages.partials.order-return-reference')
        </header>
        @if ($returnRequests->isEmpty() && $returnQuantities === [])
            <p class="return-order__panel">Позиции для возврата по этому заказу отсутствуют.</p>
        @else
            @include('pages.partials.account-order-return')
        @endif
        @if ($canLinkToAccount || ! $showReturnForm)
            <footer class="return-order__footer">
                @if ($canLinkToAccount)
                    <p>Войдите с подтверждённым номером из заказа, чтобы сохранить его в личном кабинете.</p>
                    <a href="{{ route('account') }}">Перейти в личный кабинет</a>
                @endif
                @unless ($showReturnForm)
                    <a href="{{ route('customer-returns.index') }}">Условия возврата</a>
                @endunless
            </footer>
        @endif
    </div>
</main>
@endsection
