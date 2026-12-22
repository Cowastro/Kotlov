{{-- «Новогодний подарок» ЭкоКамин: one fireplace with its own end date (EcokaminPromotion::giftProduct). --}}
@if($giftProduct ?? null)
@php
    $giftImage = $giftProduct->imagePaths() !== [] ? $giftProduct->imageUrl(0) : null;
    $giftUrl = '/'.$giftProduct->category->slug.'/'.$giftProduct->slug;
@endphp
<style>
    .eco-gift{padding:56px 0;background:#fff}
    .eco-gift__card{position:relative;display:grid;grid-template-columns:minmax(0,1.15fr) minmax(0,.85fr);overflow:hidden;border-radius:28px;background:linear-gradient(120deg,#7d1020,#b3182c 60%,#c9273b);color:#fff;box-shadow:0 28px 70px rgba(125,16,32,.25)}
    .eco-gift__copy{padding:48px 40px 48px 52px}
    .eco-gift__copy h2,.eco-gift__copy p,.eco-gift__copy li{color:#fff}
    .eco-gift__copy h2{margin:18px 0 12px;font-size:clamp(28px,3vw,44px);line-height:1.1}
    .eco-gift__kicker{display:inline-block;padding:9px 16px;border-radius:999px;background:#12803a;font-weight:700}
    .eco-gift__price{display:flex;flex-wrap:wrap;align-items:baseline;gap:14px;margin:22px 0}
    .eco-gift__price b{font-size:clamp(30px,3.2vw,44px);line-height:1}
    .eco-gift__price s{font-size:20px;opacity:.75}
    .eco-gift__price span{padding:6px 12px;border-radius:999px;background:#fff;color:#b3182c;font-weight:700}
    .eco-gift__copy ul{display:grid;grid-template-columns:1fr 1fr;gap:8px 20px;margin:0 0 24px;padding:0 0 0 18px}
    .eco-gift__copy li{list-style:disc}
    .eco-gift__until{margin:16px 0 0;opacity:.85}
    .eco-gift__media{display:flex;align-items:center;justify-content:center;padding:24px;background:#fff}
    .eco-gift__media img{width:auto;max-width:100%;height:440px;object-fit:contain}
    @media(max-width:767px){.eco-gift{padding:36px 0}.eco-gift__card{grid-template-columns:1fr;border-radius:20px}.eco-gift__copy{padding:28px 20px}.eco-gift__copy ul{grid-template-columns:1fr}.eco-gift__media{order:-1;padding:16px}.eco-gift__media img{height:300px}}
</style>
<section class="eco-gift" id="novogodniy-podarok">
    <div class="container">
        <article class="eco-gift__card">
            <div class="eco-gift__copy">
                <span class="eco-gift__kicker">Новогодний подарок</span>
                <h2>Камин Мадрид на&nbsp;дровнике Гигант слева</h2>
                <p class="mb-0">Графит, чёрный шамот.</p>
                <div class="eco-gift__price">
                    <b>{{ number_format((float) $giftProduct->price, 2, '.', ' ') }} BYN</b>
                    <s>{{ number_format((float) $giftProduct->price_old, 2, '.', ' ') }} BYN</s>
                    <span>−{{ (int) $giftProduct->discount_percent }}%</span>
                </div>
                <ul>
                    <li>Мощность 8 кВт</li>
                    <li>Большие стёкла</li>
                    <li>Вторичный дожиг</li>
                    <li>Встроенный шибер</li>
                    <li>Вместительный дровник</li>
                    <li>Патрубок 200 мм</li>
                </ul>
                <a href="{{ $giftUrl }}" class="tf-btn btn-white">Смотреть камин</a>
                <p class="eco-gift__until">Цена действует до {{ $giftProduct->sale_ends_at->timezone('Europe/Minsk')->format('d.m.Y') }} включительно</p>
            </div>
            @if($giftImage)
            <a href="{{ $giftUrl }}" class="eco-gift__media" aria-label="{{ $giftProduct->name }}"><img loading="lazy" src="{{ $giftImage }}" alt="{{ $giftProduct->name }}"></a>
            @endif
        </article>
    </div>
</section>
@endif
