@extends('layouts.amerce')

@section('title', 'Заявка на возврат — KOTLOV')

@section('content')
<main class="container py-4">
    <h1 class="mb-3">Возврат заказа {{ $order->number }}</h1>
    @if ($returnRequests->isEmpty() && $returnQuantities === [])
        <p>Позиции для возврата по этому заказу отсутствуют.</p>
    @else
        @include('pages.partials.account-order-return')
    @endif
    <a class="tf-btn btn-white btn-stroke mt-3" href="{{ route('customer-returns.index') }}">Условия возврата</a>
</main>
@endsection
