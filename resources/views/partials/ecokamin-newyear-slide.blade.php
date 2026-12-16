{{-- Новогодний слайд главной на время акции ЭкоКамин (декабрь 2026): заменяет слайды Primo, акции, ПРАЙМ и Шамана.
     Скидки и цены «от» считаются по товарам акции: топки, камины, печи-камины. --}}
@php
    $nyShowcase = \App\Support\Promotions\EcokaminPromotion::showcase();
    $nyEnds = \App\Support\Promotions\EcokaminPromotion::endsAt();
    $nyAll = collect($nyShowcase['all'] ?? []);
    $nyIsStove = fn ($product): bool => str_contains(mb_strtolower($product->name), 'печь-камин');
    $nyGroups = [
        'topki' => ['label' => 'Каминные топки', 'note' => 'Дельта, Вега, Альфа, Primo', 'art' => 'kaminnaya-topka-ekokamin-delta-800-lpb-dva-stekla-levaya-printing-podovoe-gorenie-chernyiy-shamot',
            'items' => $nyAll->filter(fn ($p): bool => \App\Support\Promotions\EcokaminPromotion::isFirebox($p))],
        'kaminy' => ['label' => 'Камины', 'note' => 'Родос, Мадрид, Мюнхен, Прага', 'art' => 'kamin-praga-uglovoy-pravyiy-chernyiy-shamot-belyiy',
            'items' => $nyAll->reject(fn ($p): bool => \App\Support\Promotions\EcokaminPromotion::isFirebox($p) || $nyIsStove($p))],
        'bavaria' => ['label' => 'Печи-камины', 'note' => 'Бавария, Деревенька', 'art' => 'pech-kamin-ecokamin-bavariya-optima',
            'items' => $nyAll->filter($nyIsStove)],
    ];
    $nyMax = (int) ($nyShowcase['maxDiscount'] ?? 0);
@endphp
<div class="swiper-slide">
<div class="slider-wrap slideshow-wrap rounded-20 overflow-hidden ny-slide">
    <span class="ny-slide__snow" aria-hidden="true"></span>
    <span class="ny-slide__snow ny-slide__snow--far" aria-hidden="true"></span>
    <span class="ny-slide__garland" aria-hidden="true">@for($i = 0; $i < 28; $i++)<i></i>@endfor</span>
    <div class="ny-slide__layout">
        <div class="ny-slide__copy">
            <div class="ny-slide__mast"><span>ЭкоКамин</span><i></i><span>Акция до {{ $nyEnds->format('d.m.Y') }}</span></div>
            <span class="ny-slide__kicker">Новогодний</span>
            <h2 class="ny-slide__title">Ценопад</h2>
            <div class="ny-slide__discount"><small>скидки<br>до</small>−{{ $nyMax }}%</div>
            <p>Камины, каминные топки и печи-камины ЭкоКамин по новогодним ценам. Цены уже снижены — успейте до боя курантов.</p>
            <div class="ny-slide__timer" data-eco-countdown="{{ $nyEnds->toIso8601String() }}" aria-label="До конца акции">
                <span><b data-unit="d">–</b><small>дней</small></span>
                <span><b data-unit="h">–</b><small>часов</small></span>
                <span><b data-unit="m">–</b><small>минут</small></span>
            </div>
            <div class="ny-slide__actions">
                <a href="{{ route('promotions.ecokamin') }}" class="tf-btn ny-slide__btn">Все товары акции</a>
                <a href="/blog/akcii-ekokamin-dekabr-2026-skidki-do-30" class="ny-slide__more">Все акции декабря</a>
            </div>
        </div>
        <div class="ny-slide__cards" aria-label="Новогодние скидки ЭкоКамин">
            @foreach($nyGroups as $anchor => $group)
            @continue($group['items']->isEmpty())
            @php($nyArt = is_file(public_path('img/banners/ecokamin-sale/'.$group['art'].'.webp')) ? asset('img/banners/ecokamin-sale/'.$group['art'].'.webp') : null)
            <a href="{{ route('promotions.ecokamin') }}#{{ $anchor }}" class="ny-slide__card">
                <span class="ny-slide__badge">до −{{ (int) $group['items']->max(fn ($p): int => (int) $p->discount_percent) }}%</span>
                <span class="ny-slide__media">@if($nyArt)<img loading="lazy" decoding="async" src="{{ $nyArt }}" alt="{{ $group['label'] }} ЭкоКамин по акции">@endif</span>
                <strong class="ny-slide__label">{{ $group['label'] }}</strong>
                <span class="ny-slide__note">{{ $group['note'] }}</span>
                <span class="ny-slide__from">от <b>{{ number_format((float) $group['items']->min('price'), 0, '.', ' ') }}</b> BYN</span>
            </a>
            @endforeach
        </div>
    </div>
</div>
</div>
@once
@push('styles')
<style>
    .ny-slide{position:relative;width:100%;height:560px;color:#fff;isolation:isolate;background:radial-gradient(ellipse 55% 75% at 82% 100%,rgba(232,52,52,.55),rgba(232,52,52,0) 70%),radial-gradient(ellipse 50% 60% at 8% 0%,rgba(70,110,190,.45),rgba(70,110,190,0) 70%),linear-gradient(135deg,#0c1630 0%,#14234a 38%,#5b0f1a 78%,#8e1420 100%)}
    .ny-slide__snow{position:absolute;inset:-100% 0 0;z-index:0;pointer-events:none;background-image:radial-gradient(2px 2px at 20px 30px,#fff,transparent),radial-gradient(3px 3px at 120px 80px,rgba(255,255,255,.9),transparent),radial-gradient(2px 2px at 200px 150px,#fff,transparent),radial-gradient(2.5px 2.5px at 280px 40px,rgba(255,255,255,.8),transparent),radial-gradient(2px 2px at 330px 210px,#fff,transparent),radial-gradient(3px 3px at 60px 250px,rgba(255,255,255,.85),transparent);background-size:360px 280px;animation:ny-snow 14s linear infinite;opacity:.85}
    .ny-slide__snow--far{background-size:220px 180px;opacity:.4;animation-duration:24s;filter:blur(.5px)}
    @keyframes ny-snow{to{transform:translateY(50%)}}
    .ny-slide__garland{position:absolute;top:0;left:0;right:0;z-index:2;display:flex;justify-content:space-between;height:34px;padding:0 2%;pointer-events:none;background:radial-gradient(120% 60px at 50% -30px,transparent 58%,rgba(255,255,255,.25) 59%,transparent 61%)}
    .ny-slide__garland i{display:block;width:10px;height:14px;margin-top:14px;border-radius:50% 50% 45% 45%;background:#ffd36a;box-shadow:0 0 10px 3px rgba(255,211,106,.7);animation:ny-blink 1.6s ease-in-out infinite}
    .ny-slide__garland i:nth-child(3n+1){background:#ff5b5b;box-shadow:0 0 10px 3px rgba(255,91,91,.7);animation-delay:.4s}
    .ny-slide__garland i:nth-child(3n+2){background:#6fd3ff;box-shadow:0 0 10px 3px rgba(111,211,255,.7);animation-delay:.8s}
    .ny-slide__garland i:nth-child(odd){margin-top:22px}
    @keyframes ny-blink{0%,100%{opacity:1}50%{opacity:.35}}
    .ny-slide__layout{position:relative;z-index:1;display:grid;grid-template-columns:minmax(0,.9fr) minmax(0,1.1fr);gap:clamp(16px,2.4vw,40px);align-items:center;height:100%;padding:52px clamp(28px,3.4vw,62px) 30px clamp(32px,4.6vw,80px);box-sizing:border-box}
    .ny-slide__layout>*{min-width:0}
    .ny-slide__mast{display:flex;align-items:center;gap:10px;margin-bottom:14px;color:#ffd36a;font-size:12px;font-weight:700;letter-spacing:.16em;text-transform:uppercase;white-space:nowrap}
    .ny-slide__mast i{width:8px;height:8px;border-radius:50%;background:#ffd36a;box-shadow:0 0 0 4px rgba(255,211,106,.2)}
    .ny-slide__kicker{display:block;font-family:Manrope,Arial,sans-serif;font-size:clamp(20px,2vw,30px);font-weight:700;letter-spacing:.3em;text-transform:uppercase;color:rgba(255,255,255,.85)}
    .ny-slide__title{margin:0;font-family:Manrope,Arial,sans-serif;font-weight:800;font-size:clamp(56px,6.6vw,108px);line-height:.95;letter-spacing:-.03em;text-transform:uppercase;color:#fff;text-shadow:0 6px 30px rgba(0,0,0,.35)}
    .ny-slide__discount{display:flex;align-items:center;gap:14px;margin:6px 0 12px;font-family:Manrope,Arial,sans-serif;font-weight:800;font-size:clamp(58px,6.4vw,104px);line-height:1;letter-spacing:-.04em;color:#ffd36a;text-shadow:0 0 28px rgba(255,211,106,.35);font-variant-numeric:lining-nums tabular-nums}
    .ny-slide__discount small{font-size:.17em;line-height:1.15;letter-spacing:.14em;text-transform:uppercase;color:#fff;font-weight:700}
    .ny-slide__copy p{max-width:470px;margin:0 0 16px;color:rgba(255,255,255,.82);font-size:15px;line-height:1.55}
    .ny-slide__timer{display:flex;gap:8px;width:max-content;margin-bottom:20px}
    .ny-slide__timer span{display:flex;flex-direction:column;align-items:center;min-width:70px;padding:9px 10px 7px;border:1px solid rgba(255,255,255,.18);border-radius:14px;background:rgba(255,255,255,.08);backdrop-filter:blur(6px)}
    .ny-slide__timer b{font-family:Manrope,Arial,sans-serif;font-size:26px;font-weight:800;line-height:1;color:#fff;font-variant-numeric:tabular-nums}
    .ny-slide__timer small{margin-top:4px;color:rgba(255,255,255,.65);font-size:10px;font-weight:600;letter-spacing:.1em;text-transform:uppercase}
    .ny-slide__actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px 18px}
    .ny-slide__btn{border-color:#ffd36a!important;background:#ffd36a!important;color:#14234a!important;font-weight:700}
    .ny-slide__btn:hover{border-color:#fff!important;background:#fff!important}
    .ny-slide__more{color:#fff;font-size:14px;font-weight:600;text-decoration:underline;text-decoration-color:rgba(255,211,106,.7);text-underline-offset:4px}
    .ny-slide__more:hover{color:#ffd36a}
    .ny-slide__cards{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:clamp(10px,1.4vw,20px);align-items:stretch;height:100%;padding:14px 0}
    .ny-slide__card{position:relative;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;min-width:0;padding:16px 12px 18px;border:1px solid rgba(255,255,255,.16);border-radius:22px;background:linear-gradient(180deg,rgba(255,255,255,.14),rgba(255,255,255,.04));color:#fff;text-align:center;text-decoration:none;backdrop-filter:blur(4px);transition:transform .3s ease,background .3s ease}
    .ny-slide__card:hover{transform:translateY(-5px);background:linear-gradient(180deg,rgba(255,255,255,.22),rgba(255,255,255,.08));color:#fff}
    .ny-slide__badge{position:absolute;top:14px;right:14px;z-index:1;padding:7px 12px;border-radius:999px;background:#e8343e;color:#fff;font-family:Manrope,Arial,sans-serif;font-size:15px;font-weight:800;line-height:1;box-shadow:0 6px 18px rgba(232,52,62,.45)}
    .ny-slide__media{display:flex;flex:1;align-items:flex-end;justify-content:center;width:100%;min-height:0;margin-bottom:12px}
    .ny-slide__media img{max-width:100%;max-height:270px;object-fit:contain;filter:drop-shadow(0 18px 24px rgba(0,0,0,.45));transition:transform .35s ease}
    .ny-slide__card:hover .ny-slide__media img{transform:scale(1.05)}
    .ny-slide__label{font-size:18px;font-weight:700;line-height:1.2}
    .ny-slide__note{margin:2px 0 8px;color:rgba(255,255,255,.65);font-size:12px;line-height:1.3}
    .ny-slide__from{color:rgba(255,255,255,.75);font-size:13px}
    .ny-slide__from b{color:#ffd36a;font-family:Manrope,Arial,sans-serif;font-size:22px;font-weight:800}
    @media(max-width:1439px){.ny-slide{height:520px}.ny-slide__media img{max-height:240px}}
    @media(max-width:1199px){.ny-slide__copy p{display:none}}
    @media(max-width:991px){.ny-slide{height:500px}.ny-slide__layout{grid-template-columns:1fr 1fr;padding:46px 28px 28px}.ny-slide__cards{grid-template-columns:repeat(2,minmax(0,1fr))}.ny-slide__card:nth-child(3){display:none}}
    @media(max-width:767px){.ny-slide{height:100%;min-height:600px}.ny-slide__layout{display:flex;flex-direction:column;align-items:stretch;gap:10px;padding:44px 18px 40px}.ny-slide__mast{margin-bottom:8px;font-size:10px}.ny-slide__kicker{font-size:16px}.ny-slide__title{font-size:46px}.ny-slide__discount{font-size:58px;margin:2px 0 8px}.ny-slide__timer{margin-bottom:12px}.ny-slide__timer span{min-width:58px;padding:6px 8px 5px}.ny-slide__timer b{font-size:20px}.ny-slide__cards{flex:1;grid-template-columns:repeat(3,minmax(0,1fr));gap:6px;min-height:0;padding:0}.ny-slide__card:nth-child(3){display:flex}.ny-slide__card{padding:28px 6px 10px;border-radius:16px}.ny-slide__badge{top:6px;right:6px;padding:5px 7px;font-size:11px}.ny-slide__media{margin-bottom:6px}.ny-slide__media img{max-height:110px}.ny-slide__label{font-size:12px}.ny-slide__note{display:none}.ny-slide__from{font-size:10px}.ny-slide__from b{font-size:15px}.ny-slide__actions .tf-btn{padding-block:10px}}
    @media (prefers-reduced-motion: reduce){.ny-slide__snow,.ny-slide__garland i{animation:none}}
</style>
@endpush
@push('scripts')
<script>
    (function () {
        if (window.__ecoCountdown) return;
        window.__ecoCountdown = true;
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
