@extends('layouts.amerce')
@section('title', 'Заказ принят — KOTLOV.BY')
@section('content')
<div style="max-width:36rem;margin:3rem auto;padding:1.5rem">
    <h1>Заказ принят</h1>
    <p>Менеджер проверит наличие и свяжется с вами. Повторно оформлять этот заказ не нужно.</p>
    <a href="{{ url('/') }}">Вернуться в каталог</a>
</div>
@endsection
