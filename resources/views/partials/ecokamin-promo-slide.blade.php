{{-- Первый слайд главной на время акции ЭкоКамин: хиты серий с ценами и таймер до конца акции. --}}
@php
    // «Камин МЮНХЕН ПРИСТЕННО-УГЛОВОЙ черный» → «Мюнхен пристенно-угловой».
    $ecoShort = function ($product): string {
        $name = preg_replace('/^(Каминная топка|Камин|Печь-камин)\s+((ЭкоКамин|Экокамин|Ecokamin)\s+)?/iu', '', $product->name) ?? $product->name;
        $name = preg_replace('/[,\s]+(черн|графит|слонов|шамот|принтинг).*$/iu', '', $name) ?? $name;
        $name = preg_replace_callback('/(?<!\p{L})\p{Lu}{3,}(?:-\p{Lu}{3,})*(?!\p{L})/u', fn ($m) => mb_strtolower($m[0]), $name) ?? $name;

        return mb_strtoupper(mb_substr($name, 0, 1)).mb_substr($name, 1);
    };
    $ecoEnds = \Carbon\CarbonImmutable::parse(\App\Console\Commands\ApplyEcokaminOctoberSaleCommand::ENDS_AT, 'Europe/Minsk');
    $ecoDelta = ($ecokaminPromoVariant ?? 'all') === 'delta';
    $ecoFireplaces = ($ecokaminPromoVariant ?? 'all') === 'fireplaces';
    // A sale product shown as a cut-out with fire when the banner art has one (public/img/banners/ecokamin-sale/{slug}.webp).
    $ecoArt = fn ($product): ?string => is_file(public_path('img/banners/ecokamin-sale/'.$product->slug.'.webp'))
        ? asset('img/banners/ecokamin-sale/'.$product->slug.'.webp') : null;
@endphp
<div class="slider-wrap slideshow-wrap rounded-20 overflow-hidden eco-promo-slide">
    <span class="eco-promo-slide__word" aria-hidden="true">−{{ $ecokaminPromoMaxDiscount }}%</span>
    <div class="eco-promo-slide__layout">
        <div class="eco-promo-slide__copy">
            <div class="eco-promo-slide__mast"><span>ЭкоКамин</span><i></i><span>Акция до {{ $ecoEnds->format('d.m') }}</span></div>
            @if($ecoDelta)
            <span class="eco-promo-slide__kicker">Каминные топки</span>
            @elseif($ecoFireplaces)
            <span class="eco-promo-slide__kicker">Камины и печи-камины</span>
            @else
            <span class="eco-promo-slide__kicker">Камины и топки</span>
            @endif
            <h2 class="eco-promo-slide__title"><small>до</small>−{{ $ecokaminPromoMaxDiscount }}%</h2>
            @if($ecoDelta)
            <p>Вега и Дельта с белым шамотом из наличия −25%, угловые Дельта −28%, остальные −20%; Альфа и Primo 700 по акционным ценам.</p>
            @elseif($ecoFireplaces)
            <p>Новинки декабря: Мадрид и Мюнхен Гигант, Родос 800/900 −25%; угловые Прага −30%; Деревенька −25%; Бавария −15%.</p>
            @else
            <p>Мадрид и Мюнхен Гигант, Родос −25%, угловые Прага −30%, топки Вега и Дельта до −28%, Деревенька −25% — по ценам производителя.</p>
            @endif
            <div class="eco-promo-slide__timer" data-eco-countdown="{{ $ecoEnds->toIso8601String() }}" aria-label="До конца акции">
                <span><b data-unit="d">–</b><small>дней</small></span>
                <span><b data-unit="h">–</b><small>часов</small></span>
                <span><b data-unit="m">–</b><small>минут</small></span>
            </div>
            <div class="eco-promo-slide__actions">
                @if($ecoDelta)
                <a href="{{ route('promotions.ecokamin') }}#topki" class="tf-btn btn-white">Все топки по акции</a>
                <a href="{{ route('promotions.ecokamin') }}#kaminy" class="eco-promo-slide__more">Камины по акции</a>
                @elseif($ecoFireplaces)
                <a href="{{ route('promotions.ecokamin') }}#kaminy" class="tf-btn btn-white">Все камины по акции</a>
                <a href="{{ route('promotions.ecokamin') }}#bavaria" class="eco-promo-slide__more">Деревенька −25%, Бавария −15%</a>
                @else
                <a href="{{ route('promotions.ecokamin') }}" class="tf-btn btn-white">Все товары акции</a>
                <a href="{{ route('promotions.ecokamin') }}#topki" class="eco-promo-slide__more">Топки до −28%</a>
                @endif
            </div>
        </div>
        <div class="eco-promo-slide__products" aria-label="{{ $ecoDelta ? 'Каминные топки по акции' : ($ecoFireplaces ? 'Камины по акции' : 'Хиты акции ЭкоКамин') }}">
            @foreach($ecokaminPromoHits->take(3) as $hit)
            @php($ecoHitArt = $ecoArt($hit))
            <a href="/{{ $hit->category->slug }}/{{ $hit->slug }}" class="eco-promo-slide__product{{ $ecoHitArt ? '' : ' eco-promo-slide__product--photo' }}">
                <span class="eco-promo-slide__media"><img loading="lazy" decoding="async" src="{{ $ecoHitArt ?: $hit->image_url }}" alt="{{ $hit->name }}"><span class="eco-promo-slide__offer">−{{ $hit->discount_percent }}%</span></span>
                <span class="eco-promo-slide__name">{{ \Illuminate\Support\Str::limit($ecoShort($hit), 30) }}</span>
                <span class="eco-promo-slide__price"><del>{{ number_format((float) $hit->price_old, 0, '.', ' ') }}</del>{{ number_format((float) $hit->price, 0, '.', ' ') }} BYN</span>
            </a>
            @endforeach
        </div>
    </div>
</div>
@once
@push('styles')
<style>
    .eco-promo-slide{position:relative;width:100%;height:560px;color:#111;isolation:isolate;background:radial-gradient(ellipse 45% 65% at 78% 80%,rgba(220,70,70,.16),rgba(220,70,70,0) 70%),radial-gradient(ellipse 40% 50% at 12% 0%,rgba(255,255,255,.9),rgba(255,255,255,0) 70%),var(--bg-2,#F6F4F3)}
    .eco-promo-slide:after{position:absolute;inset:0;z-index:3;pointer-events:none;border-radius:inherit;box-shadow:inset 0 0 0 1px rgba(17,17,17,.06);content:""}
    .eco-promo-slide__word{position:absolute;right:-1%;top:-8%;z-index:0;font-family:Manrope,Arial,sans-serif;font-weight:800;font-size:clamp(170px,21vw,320px);line-height:1;letter-spacing:-.04em;color:transparent;-webkit-text-stroke:1.5px rgba(220,70,70,.12);user-select:none;white-space:nowrap}
    .eco-promo-slide__layout{position:relative;z-index:1;display:grid;grid-template-columns:minmax(0,.82fr) minmax(0,1.18fr);gap:clamp(16px,2vw,36px);align-items:center;height:100%;padding:34px clamp(28px,3.4vw,62px) 26px clamp(32px,4.6vw,80px);box-sizing:border-box}
    .eco-promo-slide__layout>*{min-width:0}
    .eco-promo-slide__word,.eco-promo-slide__title,.eco-promo-slide__timer b,.eco-promo-slide__offer,.eco-promo-slide__price{font-variant-numeric:lining-nums tabular-nums;font-feature-settings:"lnum" 1}
    .eco-promo-slide__mast{display:flex;align-items:center;gap:10px;margin-bottom:18px;color:var(--primary,#DC4646);font-size:12px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;white-space:nowrap}
    .eco-promo-slide__mast i{display:block;width:8px;height:8px;border-radius:50%;background:var(--primary,#DC4646);box-shadow:0 0 0 4px rgba(220,70,70,.15)}
    .eco-promo-slide__kicker{display:block;margin-bottom:4px;color:#6b6b6b;font-size:13px;font-weight:600;letter-spacing:.12em;text-transform:uppercase}
    .eco-promo-slide__title{display:flex;align-items:baseline;gap:12px;margin:0 0 12px;font-family:Manrope,Arial,sans-serif;font-weight:800;font-size:clamp(70px,8vw,128px);line-height:.95;letter-spacing:-.04em;color:var(--primary,#DC4646)}
    .eco-promo-slide__title small{color:#111;font-size:.2em;font-weight:700;letter-spacing:.14em;text-transform:uppercase}
    .eco-promo-slide__copy p{max-width:470px;margin:0 0 18px;color:#4d4d4d;font-size:15px;line-height:1.55}
    .eco-promo-slide__timer{display:flex;align-items:stretch;gap:8px;width:max-content;margin-bottom:22px}
    .eco-promo-slide__timer span{display:flex;flex-direction:column;align-items:center;min-width:70px;padding:9px 10px 7px;border-radius:14px;background:#fff;box-shadow:0 6px 18px rgba(17,17,17,.06)}
    .eco-promo-slide__timer b{font-family:Manrope,Arial,sans-serif;font-size:26px;font-weight:800;line-height:1;color:#111}
    .eco-promo-slide__timer small{margin-top:4px;color:#8a8a8a;font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:.1em}
    .eco-promo-slide__actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px 18px}
    .eco-promo-slide__actions .tf-btn{border-color:#111;background:#111;color:#fff}
    .eco-promo-slide__actions .tf-btn:hover{border-color:var(--primary,#DC4646);background:var(--primary,#DC4646);color:#fff}
    .eco-promo-slide__more{color:#111;font-size:14px;font-weight:600;text-decoration:underline;text-decoration-color:rgba(220,70,70,.5);text-underline-offset:4px}
    .eco-promo-slide__more:hover{color:var(--primary,#DC4646)}
    .eco-promo-slide__products{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));align-items:end;gap:clamp(10px,1.6vw,22px);height:100%;padding:18px 0}
    .eco-promo-slide__product{display:flex;flex-direction:column;align-items:center;justify-content:flex-end;height:100%;min-width:0;padding:14px 12px 16px;border-radius:20px;background:#fff;color:#111;text-decoration:none;text-align:center;box-shadow:0 14px 34px rgba(17,17,17,.07);transition:transform .3s ease,box-shadow .3s ease}
    .eco-promo-slide__product:hover{transform:translateY(-4px);box-shadow:0 22px 44px rgba(17,17,17,.12)}
    .eco-promo-slide__media{position:relative;display:flex;align-items:flex-end;justify-content:center;width:100%;height:300px;margin-bottom:12px}
    .eco-promo-slide__media img{max-width:100%;max-height:100%;object-fit:contain;filter:drop-shadow(0 16px 20px rgba(17,17,17,.16));transition:transform .35s ease}
    .eco-promo-slide__product:hover .eco-promo-slide__media img{transform:scale(1.04)}
    .eco-promo-slide__product--photo .eco-promo-slide__media img{filter:none}
    .eco-promo-slide__offer{position:absolute;top:0;right:0;padding:6px 10px;border-radius:999px;background:var(--primary,#DC4646);color:#fff;font-family:Manrope,Arial,sans-serif;font-size:14px;font-weight:800;line-height:1}
    .eco-promo-slide__name{display:block;max-width:100%;margin-bottom:4px;overflow:hidden;color:#4d4d4d;font-size:12px;font-weight:600;line-height:1.3;letter-spacing:.04em;text-overflow:ellipsis;text-transform:uppercase;white-space:nowrap}
    .eco-promo-slide__price{display:flex;align-items:baseline;justify-content:center;gap:8px;color:#111;font-family:Manrope,Arial,sans-serif;font-size:19px;font-weight:800;white-space:nowrap}
    .eco-promo-slide__price del{color:#9a9a9a;font-size:12px;font-weight:500}
    @media(max-width:1439px){.eco-promo-slide{height:520px}.eco-promo-slide__media{height:300px}}
    @media(max-width:1199px){.eco-promo-slide__copy p{display:none}.eco-promo-slide__layout{grid-template-columns:minmax(0,.9fr) minmax(0,1.1fr)}}
    @media(max-width:991px){.eco-promo-slide{height:500px}.eco-promo-slide__layout{grid-template-columns:minmax(0,1fr) minmax(0,1fr);padding:30px}.eco-promo-slide__products{grid-template-columns:repeat(2,minmax(0,1fr))}.eco-promo-slide__product:nth-child(3){display:none}.eco-promo-slide__media{height:270px}}
    @media(max-width:767px){.eco-promo-slide{height:640px}.eco-promo-slide__word{display:none}.eco-promo-slide__layout{display:flex;flex-direction:column;align-items:stretch;gap:12px;padding:28px 20px 40px}.eco-promo-slide__mast{margin-bottom:12px;font-size:10px}.eco-promo-slide__mast i{width:24px}.eco-promo-slide__title{font-size:78px;margin-bottom:10px}.eco-promo-slide__timer{margin-bottom:14px}.eco-promo-slide__timer span{min-width:58px;padding:6px 8px 5px}.eco-promo-slide__timer b{font-size:22px}.eco-promo-slide__products{flex:1;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;min-height:0}.eco-promo-slide__product:nth-child(3){display:flex}.eco-promo-slide__media{flex:1;height:auto;min-height:0;margin-bottom:6px}.eco-promo-slide__offer{top:auto;bottom:4px;right:-2px;width:40px;height:40px;font-size:12px}.eco-promo-slide__name{font-size:10px;letter-spacing:.03em}.eco-promo-slide__price{flex-wrap:wrap;gap:0 4px;font-size:16px;white-space:normal}.eco-promo-slide__price del{font-size:9px}.eco-promo-slide__actions{gap:4px 14px}}
    @media(max-width:400px){.eco-promo-slide__title{font-size:66px}}
    @media(max-width:767px) and (max-height:760px){.eco-promo-slide__layout{gap:8px;padding:22px 18px 36px}.eco-promo-slide__mast{margin-bottom:8px}.eco-promo-slide__title{font-size:62px;margin-bottom:6px}.eco-promo-slide__timer{margin-bottom:10px}.eco-promo-slide__timer span{padding:4px 8px 3px}.eco-promo-slide__timer b{font-size:19px}.eco-promo-slide__actions .tf-btn{padding-block:10px}}
</style>
@endpush
@push('scripts')
<script>
    (function () {
        function tick() {
            document.querySelectorAll('[data-eco-countdown]').forEach(function (box) {
                var left = Math.max(0, new Date(box.getAttribute('data-eco-countdown')).getTime() - Date.now());
                var values = {d: Math.floor(left / 864e5), h: Math.floor(left / 36e5) % 24, m: Math.floor(left / 6e4) % 60};
                Object.keys(values).forEach(function (unit) {
                    var el = box.querySelector('[data-unit="' + unit + '"]');
                    if (el) el.textContent = String(values[unit]).padStart(2, '0');
                });
            });
        }
        tick();
        setInterval(tick, 30000);
    })();
</script>
@endpush
@endonce
