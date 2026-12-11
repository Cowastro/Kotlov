@extends('commercial-portal.layout', ['title' => 'Предложение '.$offer['number'], 'linkAccess' => true])
@section('content')
@if($preview)<div class="notice">Предпросмотр ссылки «У кого есть ссылка». Данные получателя скрыты. Сохранение отключено.</div>@endif
@if(session('portal_success'))<div class="notice" role="status">{{ session('portal_success') }}</div>@endif
@if($accountSaveNotice)<div class="notice {{ $accountSaveNotice['error'] ? 'error' : '' }}" role="status">{{ $accountSaveNotice['text'] }}</div>@endif
@if($errors->any())<div class="notice error">{{ $errors->first() }}</div>@endif
<section class="card hero">
    <div class="eyebrow">Коммерческое предложение</div><h1>№ {{ $offer['number'] }}</h1>
    <div class="meta"><span>от {{ $offer['issued_at'] }}</span>@if($offer['valid_until'])<span>действительно до {{ $offer['valid_until'] }}</span>@endif</div>
    <a class="summary-jump" href="#offer-summary">К итогу и сохранению</a>
</section>
<div class="grid"><section class="card section"><h2>Состав предложения</h2>
@foreach($offer['items'] as $item)
    <article class="item public-offer-item {{ $item['image_url'] ? 'has-image' : '' }}">
        @if($item['image_url'])<div class="item-photo"><img class="item-image" src="{{ $item['image_url'] }}" alt="{{ $item['name'] }}" loading="lazy" decoding="async" referrerpolicy="no-referrer" onerror="this.parentElement.hidden = true; this.closest('article').classList.remove('has-image')"></div>@endif
        <div class="item-details"><h3>{{ $item['name'] }}</h3><div class="sku">{{ $item['sku'] }} · {{ rtrim(rtrim(number_format((float)$item['quantity'],3,',',' '),'0'),',') }} {{ $item['unit'] }}</div>
        <div class="item-availability" data-availability="{{ $item['availability'] }}">{{ $item['availability_label'] }}</div>
        <p class="availability-help">{{ $item['availability'] === 'in_stock' ? 'По актуальным данным каталога. Резерв не оформлен.' : 'Наличие всего количества и срок поставки подтвердит менеджер.' }}</p>
        @if($item['catalog_url'])<a class="catalog-link" href="{{ $item['catalog_url'] }}" target="_blank" rel="noopener noreferrer">Посмотреть товар на сайте ↗</a>@endif</div>
        <div class="price"><strong>{{ number_format((float)$item['line_total'],2,',',' ') }} {{ $offer['currency'] }}</strong><span class="small">{{ number_format((float)$item['unit_price'],2,',',' ') }} за {{ $item['unit'] }}</span></div>
    </article>
@endforeach
</section><aside><div class="card summary" id="offer-summary" tabindex="-1">
    <div class="sum-row"><span>Товары</span><strong>{{ number_format((float)$offer['subtotal'],2,',',' ') }}</strong></div>
    @if((float)$offer['discount_total']>0)<div class="sum-row"><span>Скидка</span><strong>− {{ number_format((float)$offer['discount_total'],2,',',' ') }}</strong></div>@endif
    @if((float)$offer['delivery_price']>0)<div class="sum-row"><span>Доставка</span><strong>{{ number_format((float)$offer['delivery_price'],2,',',' ') }}</strong></div>@endif
    <div class="sum-row total"><span>Итого</span><span>{{ number_format((float)$offer['total'],2,',',' ') }} {{ $offer['currency'] }}</span></div>
    <div class="account-save">
        @if($preview)<button class="button save-offer" type="button" disabled>Сохранить предложение</button>
        @elseif($savedToAccount)<a class="button secondary" href="{{ route('account.offers.index') }}">Сохранено · Мои КП</a>
        @else<form method="post" action="{{ $urls['save'] }}">@csrf<button class="button save-offer" type="submit">Сохранить предложение</button></form>@endif
        <p class="small">@guest Создайте кабинет, чтобы сохранить предложение в разделе «Мои КП». @else Сохранить КП может только аккаунт с подтверждённым email получателя. @endguest</p>
        <p class="small"><a href="{{ route('partners') }}#company-connect">Для компаний: стать B2B-партнёром</a></p>
    </div>
    <a class="button secondary" href="{{ $urls['pdf'] }}" target="_blank" rel="noopener noreferrer">Открыть PDF</a>
    <p class="small">Состав и условия заказа согласуйте с менеджером.</p>
</div></aside></div>
@endsection
