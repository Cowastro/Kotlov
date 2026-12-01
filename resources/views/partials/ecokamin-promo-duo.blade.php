{{-- Акция ЭкоКамин внизу главной: три предложения месяца в стиле KOTLOV (светлые карточки, красный акцент). --}}
@php
    $ecoOffers = collect($ecokaminPromoOffers ?? []);
    $ecoEndsAt = \App\Support\Promotions\EcokaminPromotion::endsAt();
    $ecoArt = fn ($product): ?string => $product && is_file(public_path('img/banners/ecokamin-sale/'.$product->slug.'.webp'))
        ? asset('img/banners/ecokamin-sale/'.$product->slug.'.webp') : null;
    $ecoTopDiscount = (int) $ecoOffers->max('discount');
@endphp
@if($ecoOffers->isNotEmpty())
<section class="container flat-spacing kt-eco" aria-labelledby="kt-eco-title">
    <div class="kt-eco__head">
        <div>
            <span class="kt-eco__kicker"><i></i>Акция ЭкоКамин · до {{ $ecoEndsAt->format('d.m.Y') }}</span>
            <h3 id="kt-eco-title" class="kt-eco__heading">Скидки до {{ $ecoTopDiscount }}% на камины, топки и печи-камины</h3>
        </div>
        <a href="{{ route('promotions.ecokamin') }}" class="tf-btn btn-white btn-stroke kt-eco__all">Все товары акции</a>
    </div>
    <div class="kt-eco__grid">
        @foreach($ecoOffers as $key => $offer)
        @php($ecoProduct = $offer['product'])
        @php($ecoArtUrl = $ecoArt($ecoProduct))
        <a href="{{ route('promotions.ecokamin') }}#{{ $offer['anchor'] }}" class="kt-eco__card kt-eco__card--{{ $key }}">
            <span class="kt-eco__badge">{{ $key === 'topki' ? 'до ' : '' }}−{{ $offer['discount'] }}%</span>
            <span class="kt-eco__label">{{ $offer['kicker'] }}</span>
            <strong class="kt-eco__title">{{ $offer['title'] }}</strong>
            <span class="kt-eco__text">{{ $offer['text'] }}</span>
            <span class="kt-eco__media{{ $ecoArtUrl ? '' : ' is-photo' }}">
                <img loading="lazy" decoding="async" src="{{ $ecoArtUrl ?: $ecoProduct->image_url }}" alt="{{ $ecoProduct->name }}">
            </span>
            <span class="kt-eco__foot">
                <span class="kt-eco__from">от <b>{{ number_format($offer['from'], 0, '.', ' ') }} BYN</b></span>
                <span class="kt-eco__go" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none"><path d="M5 12h14m-6-6 6 6-6 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
            </span>
        </a>
        @endforeach
    </div>
</section>
<style>
    .kt-eco__head{display:flex;align-items:flex-end;justify-content:space-between;gap:24px;margin-bottom:28px}
    .kt-eco__kicker{display:inline-flex;align-items:center;gap:10px;margin-bottom:10px;color:var(--primary,#DC4646);font-size:12px;font-weight:700;letter-spacing:.14em;text-transform:uppercase}
    .kt-eco__kicker i{width:8px;height:8px;border-radius:50%;background:var(--primary,#DC4646);box-shadow:0 0 0 4px rgba(220,70,70,.15)}
    .kt-eco__heading{margin:0;max-width:720px;font-size:clamp(26px,2.6vw,40px);font-weight:700;line-height:1.15;color:#111}
    .kt-eco__all{flex:none}
    .kt-eco__grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:20px}
    .kt-eco__card{position:relative;display:grid;grid-template-rows:auto auto auto auto 1fr auto;min-height:440px;padding:28px 28px 24px;overflow:hidden;border-radius:24px;background:var(--bg-2,#F6F4F3);color:#111;text-decoration:none;isolation:isolate;transition:transform .3s ease,box-shadow .3s ease}
    .kt-eco__card:before{position:absolute;right:-30%;bottom:-35%;z-index:-1;width:85%;aspect-ratio:1;border-radius:50%;background:radial-gradient(circle,rgba(220,70,70,.16),rgba(220,70,70,0) 68%);content:""}
    .kt-eco__card:hover{transform:translateY(-4px);box-shadow:0 24px 48px rgba(17,17,17,.1)}
    .kt-eco__badge{justify-self:start;margin-bottom:18px;padding:8px 14px;border-radius:999px;background:var(--primary,#DC4646);color:#fff;font-size:20px;font-weight:800;line-height:1;letter-spacing:-.01em}
    .kt-eco__label{margin-bottom:6px;color:#6b6b6b;font-size:12px;font-weight:600;letter-spacing:.12em;text-transform:uppercase}
    .kt-eco__title{margin-bottom:8px;font-size:24px;font-weight:700;line-height:1.2}
    .kt-eco__text{max-width:320px;color:#4d4d4d;font-size:14px;line-height:1.5}
    .kt-eco__media{display:flex;align-items:flex-end;justify-content:center;min-height:0;padding:16px 0 8px}
    .kt-eco__media img{max-width:100%;max-height:220px;object-fit:contain;filter:drop-shadow(0 18px 22px rgba(17,17,17,.18));transition:transform .4s ease}
    .kt-eco__media.is-photo img{padding:10px;border-radius:16px;background:#fff;filter:none;box-shadow:0 10px 26px rgba(17,17,17,.08)}
    .kt-eco__card:hover .kt-eco__media img{transform:scale(1.04)}
    .kt-eco__foot{display:flex;align-items:center;justify-content:space-between;gap:12px;padding-top:14px;border-top:1px solid rgba(17,17,17,.08)}
    .kt-eco__from{color:#6b6b6b;font-size:14px}
    .kt-eco__from b{color:#111;font-size:20px;font-weight:800}
    .kt-eco__go{display:grid;place-items:center;width:44px;height:44px;border-radius:50%;background:#111;color:#fff;transition:background .3s ease}
    .kt-eco__card:hover .kt-eco__go{background:var(--primary,#DC4646)}
    @media(max-width:1199px){.kt-eco__grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
    @media(max-width:767px){.kt-eco__head{flex-direction:column;align-items:flex-start}.kt-eco__grid{grid-template-columns:1fr}.kt-eco__card{min-height:0;padding:22px}.kt-eco__media img{max-height:200px}}
</style>
@endif
