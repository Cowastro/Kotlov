@extends('layouts.amerce')
@section('title', 'Ссылка недоступна — KOTLOV.BY')
@section('content')
<div style="max-width:36rem;margin:3rem auto;padding:1.5rem">
    <h1>Ссылка недоступна</h1>
    <p>{{ $message }}</p>
    <p>Обратитесь к менеджеру за актуальной ссылкой. Заказ не создан.</p>
    <a href="{{ url('/') }}">Вернуться в каталог</a>
</div>
@endsection
