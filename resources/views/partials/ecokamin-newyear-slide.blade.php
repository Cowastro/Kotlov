{{-- Новогодний слайд главной на время акции ЭкоКамин (декабрь 2026) в фирменном стиле KOTLOV: тёплый светлый фон,
     красный #DC4646, чёрный, Manrope. Заменяет слайды Primo, акции, ПРАЙМ и Шамана. Скидки и цены «от» — по товарам акции. --}}
@php
    $nyShowcase = \App\Support\Promotions\EcokaminPromotion::showcase();
    $nyEnds = \App\Support\Promotions\EcokaminPromotion::endsAt();
    $nyAll = collect($nyShowcase['all'] ?? []);
    $nyIsStove = fn ($product): bool => str_contains(mb_strtolower($product->name), 'печь-камин');
    $nyGroups = [
        'topki' => ['label' => 'Каминные топки', 'art' => 'kaminnaya-topka-ekokamin-vega-800-p-podovoe-gorenie-printing',
            'items' => $nyAll->filter(fn ($p): bool => \App\Support\Promotions\EcokaminPromotion::isFirebox($p))],
        'kaminy' => ['label' => 'Камины', 'art' => 'kamin-ecokamin-rio-kr206',
            'items' => $nyAll->reject(fn ($p): bool => \App\Support\Promotions\EcokaminPromotion::isFirebox($p) || $nyIsStove($p))],
        'bavaria' => ['label' => 'Печи-камины', 'art' => 'pech-kamin-ecokamin-bavariya-optima',
            'items' => $nyAll->filter($nyIsStove)],
    ];
    $nyGroups = array_filter($nyGroups, fn (array $group): bool => $group['items']->isNotEmpty());
    $nyMax = (int) ($nyShowcase['maxDiscount'] ?? 0);
    $nyArt = fn (string $slug): ?string => is_file(public_path('img/banners/ecokamin-sale/'.$slug.'.webp')) ? asset('img/banners/ecokamin-sale/'.$slug.'.webp') : null;
@endphp
<div class="swiper-slide">
<div class="slider-wrap slideshow-wrap rounded-20 overflow-hidden ny-slide">
    <svg width="0" height="0" style="position:absolute" aria-hidden="true">
        <defs>
            <symbol id="ny-flake" viewBox="0 0 40 40"><g fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M20 2v36M4.4 11l31.2 18M4.4 29l31.2-18"/><path d="M20 8l-4-4m4 4 4-4M20 32l-4 4m4-4 4 4M9.6 14l-5.4-1.4m5.4 1.4L8.2 8.6M30.4 26l5.4 1.4m-5.4-1.4 1.4 5.4M9.6 26l-1.4 5.4M9.6 26l-5.4 1.4M30.4 14l1.4-5.4M30.4 14l5.4-1.4"/></g></symbol>
            <radialGradient id="ny-ball-red" cx="35%" cy="30%" r="75%"><stop offset="0" stop-color="#ff9a8f"/><stop offset=".35" stop-color="#e5534f"/><stop offset="1" stop-color="#9e1f22"/></radialGradient>
            <radialGradient id="ny-ball-dark" cx="35%" cy="30%" r="75%"><stop offset="0" stop-color="#6a6a6a"/><stop offset=".35" stop-color="#262626"/><stop offset="1" stop-color="#050505"/></radialGradient>
            <radialGradient id="ny-ball-white" cx="35%" cy="30%" r="75%"><stop offset="0" stop-color="#fff"/><stop offset=".5" stop-color="#efe9e6"/><stop offset="1" stop-color="#c9bfba"/></radialGradient>
        </defs>
    </svg>
    <span class="ny-slide__year" aria-hidden="true">2027</span>
    <span class="ny-slide__glow" aria-hidden="true"></span>
    <span class="ny-slide__flakes" aria-hidden="true">
        @foreach([[6, 18, 34], [31, 82, 22], [47, 10, 18], [58, 64, 28], [72, 26, 16], [88, 78, 30], [94, 40, 20], [40, 92, 14], [20, 60, 12]] as [$x, $y, $s])
        <svg style="left:{{ $x }}%;top:{{ $y }}%;width:{{ $s }}px;height:{{ $s }}px;animation-delay:-{{ $x / 10 }}s"><use href="#ny-flake"/></svg>
        @endforeach
    </span>
    <span class="ny-slide__balls" aria-hidden="true">
        @foreach([['red', 2.2, 52, 40], ['white', 5.4, 18, 30], ['dark', 8.4, 70, 26]] as [$tone, $x, $len, $size])
        <span class="ny-slide__ball" style="right:{{ $x }}%;--len:{{ $len }}px;--size:{{ $size }}px;animation-delay:-{{ $x / 7 }}s">
            <i></i>
            <svg viewBox="0 0 40 46"><rect x="15" y="0" width="10" height="7" rx="2" fill="#c9a24c"/><circle cx="20" cy="26" r="19" fill="url(#ny-ball-{{ $tone }})"/><ellipse cx="13" cy="18" rx="5" ry="3" fill="#fff" opacity=".55" transform="rotate(-35 13 18)"/></svg>
        </span>
        @endforeach
    </span>

    <div class="ny-slide__layout">
        <div class="ny-slide__copy">
            <div class="ny-slide__mast"><strong>KOTLOV</strong><i></i><span>ЭкоКамин</span><i></i><span>до {{ $nyEnds->format('d.m.Y') }}</span></div>
            <h2 class="ny-slide__title">Новогодний <em>ценопад</em></h2>
            <p>Камины, каминные топки и печи-камины ЭкоКамин по новогодним ценам. Скидка уже в цене — успейте до конца января.</p>
            <span class="ny-slide__tag ny-slide__tag--mobile" aria-hidden="true"><span class="ny-slide__tag-hole"></span><small>скидки до</small><b>−{{ $nyMax }}%</b><span class="ny-slide__tag-bow"></span></span>
            <div class="ny-slide__timer" data-eco-countdown="{{ $nyEnds->toIso8601String() }}" aria-label="До конца акции">
                <span><b data-unit="d">–</b><small>дней</small></span><em>:</em>
                <span><b data-unit="h">–</b><small>часов</small></span><em>:</em>
                <span><b data-unit="m">–</b><small>минут</small></span>
            </div>
            <div class="ny-slide__actions">
                <a href="{{ route('promotions.ecokamin') }}" class="tf-btn ny-slide__btn">Все товары акции</a>
                <a href="/blog/akcii-ekokamin-dekabr-2026-skidki-do-30" class="ny-slide__more">Подробнее об акции</a>
            </div>
        </div>

        <div class="ny-slide__stage">
            <a href="{{ route('promotions.ecokamin') }}" class="ny-slide__tag" aria-label="Скидки до {{ $nyMax }}%">
                <span class="ny-slide__tag-hole"></span>
                <small>скидки до</small>
                <b>−{{ $nyMax }}%</b>
                <span class="ny-slide__tag-bow"></span>
            </a>
            <div class="ny-slide__products">
                @foreach($nyGroups as $anchor => $group)
                @php($nyImg = $nyArt($group['art']))
                <a href="{{ route('promotions.ecokamin') }}#{{ $anchor }}" class="ny-slide__product ny-slide__product--{{ $anchor }}">
                    <span class="ny-slide__media">@if($nyImg)<img loading="lazy" decoding="async" src="{{ $nyImg }}" alt="{{ $group['label'] }} ЭкоКамин по новогодней акции">@endif</span>
                    <span class="ny-slide__chip">
                        <span class="ny-slide__chip-top"><strong>{{ $group['label'] }}</strong><em>до −{{ (int) $group['items']->max(fn ($p): int => (int) $p->discount_percent) }}%</em></span>
                        <span class="ny-slide__from">от <b>{{ number_format((float) $group['items']->min('price'), 0, '.', ' ') }}</b> BYN</span>
                    </span>
                </a>
                @endforeach
            </div>
        </div>
    </div>
</div>
</div>
@once
@push('styles')
<style>
    .ny-slide{--ny-red:var(--primary,#DC4646);position:relative;width:100%;height:560px;color:#111;isolation:isolate;font-family:Manrope,Arial,sans-serif;background:radial-gradient(ellipse 42% 55% at 72% 88%,rgba(255,170,90,.28),rgba(255,170,90,0) 70%),radial-gradient(ellipse 50% 70% at 0% 0%,#fff,rgba(255,255,255,0) 60%),linear-gradient(135deg,#fbf8f6 0%,#f6f1ee 55%,#f1e7e3 100%)}
    .ny-slide:after{position:absolute;inset:0;z-index:5;pointer-events:none;border-radius:inherit;box-shadow:inset 0 0 0 1px rgba(17,17,17,.06);content:""}
    .ny-slide__year{position:absolute;left:-1%;bottom:-11%;z-index:0;font-weight:800;font-size:clamp(200px,24vw,370px);line-height:1;letter-spacing:-.06em;color:transparent;-webkit-text-stroke:1.5px rgba(220,70,70,.13);user-select:none;white-space:nowrap}
    .ny-slide__glow{position:absolute;right:6%;bottom:-18%;z-index:0;width:56%;height:70%;border-radius:50%;background:radial-gradient(ellipse at center,rgba(220,70,70,.22),rgba(220,70,70,0) 70%);filter:blur(10px)}
    .ny-slide__flakes{position:absolute;inset:0;z-index:0;pointer-events:none;color:rgba(220,70,70,.22)}
    .ny-slide__flakes svg{position:absolute;animation:ny-spin 18s linear infinite}
    .ny-slide__flakes svg:nth-child(3n){color:rgba(17,17,17,.1)}
    @keyframes ny-spin{to{transform:rotate(360deg)}}
    .ny-slide__balls{position:absolute;top:0;right:0;left:0;z-index:4;height:0;pointer-events:none}
    .ny-slide__ball{position:absolute;top:0;display:flex;flex-direction:column;align-items:center;transform-origin:50% 0;animation:ny-swing 5s ease-in-out infinite}
    .ny-slide__ball i{display:block;width:1px;height:var(--len);background:linear-gradient(#c9a24c,#d9bd7a)}
    .ny-slide__ball svg{width:var(--size);height:calc(var(--size) * 1.15);margin-top:-1px;filter:drop-shadow(0 8px 10px rgba(17,17,17,.22))}
    @keyframes ny-swing{0%,100%{transform:rotate(3deg)}50%{transform:rotate(-3deg)}}
    .ny-slide__layout{position:relative;z-index:2;display:grid;grid-template-columns:minmax(0,.86fr) minmax(0,1.14fr);gap:clamp(12px,2vw,32px);align-items:center;height:100%;padding:36px clamp(24px,3vw,56px) 0 clamp(32px,4.6vw,80px);box-sizing:border-box}
    .ny-slide__layout>*{min-width:0}
    .ny-slide__mast{display:flex;align-items:center;gap:10px;margin-bottom:18px;color:#6b6b6b;font-size:11px;font-weight:700;letter-spacing:.16em;text-transform:uppercase;white-space:nowrap}
    .ny-slide__mast strong{color:#111;font-weight:800;letter-spacing:.06em;font-size:13px}
    .ny-slide__mast i{width:5px;height:5px;border-radius:50%;background:var(--ny-red)}
    .ny-slide__title{margin:0 0 14px;font-weight:800;font-size:clamp(46px,5vw,84px);line-height:.95;letter-spacing:-.045em;color:#111}
    .ny-slide__title em{position:relative;display:inline-block;font-style:normal;color:var(--ny-red)}
    .ny-slide__title em:after{position:absolute;left:2%;right:2%;bottom:-.04em;height:.09em;border-radius:99px;background:var(--ny-red);opacity:.25;content:""}
    .ny-slide__copy p{max-width:440px;margin:0 0 20px;color:#4d4d4d;font-size:15px;line-height:1.55}
    .ny-slide__timer{display:flex;align-items:center;gap:6px;width:max-content;margin-bottom:24px}
    .ny-slide__timer em{color:var(--ny-red);font-style:normal;font-weight:800;font-size:22px;line-height:1;margin-top:-16px}
    .ny-slide__timer span{display:flex;flex-direction:column;align-items:center;min-width:66px;padding:10px 8px 8px;border-radius:14px;background:#111;box-shadow:0 10px 24px rgba(17,17,17,.14)}
    .ny-slide__timer b{font-size:26px;font-weight:800;line-height:1;color:#fff;font-variant-numeric:lining-nums tabular-nums}
    .ny-slide__timer small{margin-top:5px;color:rgba(255,255,255,.6);font-size:10px;font-weight:600;letter-spacing:.1em;text-transform:uppercase}
    .ny-slide__actions{display:flex;flex-wrap:wrap;align-items:center;gap:10px 20px}
    .ny-slide__btn{border-color:var(--ny-red)!important;background:var(--ny-red)!important;color:#fff!important;box-shadow:0 12px 26px rgba(220,70,70,.32)}
    .ny-slide__btn:hover{border-color:#111!important;background:#111!important}
    .ny-slide__more{color:#111;font-size:14px;font-weight:700;text-decoration:underline;text-decoration-color:rgba(220,70,70,.5);text-underline-offset:4px}
    .ny-slide__more:hover{color:var(--ny-red)}
    .ny-slide__copy{position:relative}.ny-slide__tag--mobile{display:none!important}
    .ny-slide__stage{position:relative;height:100%}
    .ny-slide__tag{position:absolute;top:78px;left:-2%;z-index:3;display:flex;flex-direction:column;align-items:center;justify-content:center;width:150px;height:150px;padding-top:10px;border-radius:26px 50% 50% 50%;background:var(--ny-red);color:#fff;text-decoration:none;box-shadow:0 18px 36px rgba(220,70,70,.38);transform:rotate(-10deg);transition:transform .3s ease}
    .ny-slide__tag:hover{color:#fff;transform:rotate(-4deg) scale(1.04)}
    .ny-slide__tag-hole{position:absolute;top:16px;left:16px;width:12px;height:12px;border-radius:50%;background:#f6f1ee;box-shadow:inset 0 1px 2px rgba(0,0,0,.25)}
    .ny-slide__tag small{font-size:11px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;opacity:.85}
    .ny-slide__tag b{font-size:46px;font-weight:800;line-height:1;letter-spacing:-.04em;font-variant-numeric:lining-nums}
    .ny-slide__tag-bow{position:absolute;top:-10px;left:-14px;width:44px;height:30px;background:radial-gradient(ellipse 45% 50% at 25% 50%,#111 60%,transparent 62%),radial-gradient(ellipse 45% 50% at 75% 50%,#111 60%,transparent 62%);transform:rotate(-30deg)}
    .ny-slide__products{display:grid;grid-template-columns:1fr 1.12fr 1fr;align-items:end;gap:clamp(6px,1vw,16px);height:100%}
    .ny-slide__product{position:relative;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;height:100%;min-width:0;padding-bottom:22px;color:#111;text-decoration:none}
    .ny-slide__media{display:flex;flex:1;align-items:flex-end;justify-content:center;width:100%;min-height:0;margin-bottom:-26px}
    .ny-slide__media img{max-width:100%;max-height:300px;object-fit:contain;filter:drop-shadow(0 26px 26px rgba(17,17,17,.24));transition:transform .4s ease}
    .ny-slide__product--kaminy .ny-slide__media img{max-height:360px}
    .ny-slide__product:hover .ny-slide__media img{transform:translateY(-6px) scale(1.03)}
    .ny-slide__chip{position:relative;z-index:1;display:flex;flex-direction:column;gap:4px;width:min(100%,220px);padding:12px 14px;border-radius:16px;background:rgba(255,255,255,.92);backdrop-filter:blur(8px);box-shadow:0 14px 30px rgba(17,17,17,.1);transition:box-shadow .3s ease}
    .ny-slide__product:hover .ny-slide__chip{box-shadow:0 18px 36px rgba(220,70,70,.22)}
    .ny-slide__chip-top{display:flex;align-items:center;justify-content:space-between;gap:8px}
    .ny-slide__chip strong{font-size:14px;font-weight:700;line-height:1.2}
    .ny-slide__chip em{flex:none;padding:4px 8px;border-radius:999px;background:var(--ny-red);color:#fff;font-style:normal;font-size:12px;font-weight:800}
    .ny-slide__from{color:#6b6b6b;font-size:12px}
    .ny-slide__from b{color:#111;font-size:20px;font-weight:800;font-variant-numeric:lining-nums}
    @media(max-width:1439px){.ny-slide{height:520px}.ny-slide__media img{max-height:270px}.ny-slide__product--kaminy .ny-slide__media img{max-height:320px}.ny-slide__tag{width:130px;height:130px}.ny-slide__tag b{font-size:40px}}
    @media(max-width:1199px){.ny-slide__copy p{display:none}.ny-slide__chip{padding:10px}.ny-slide__chip-top{flex-direction:column;align-items:flex-start}}
    @media(max-width:991px){.ny-slide{height:500px}.ny-slide__layout{grid-template-columns:1fr 1fr;padding:30px 24px 0}.ny-slide__products{grid-template-columns:1fr 1fr}.ny-slide__product--bavaria{display:none}.ny-slide__tag{top:40px;width:110px;height:110px}.ny-slide__tag b{font-size:32px}.ny-slide__ball:nth-child(n+3){display:none}}
    @media(max-width:767px){
        .ny-slide{height:100%;min-height:600px;background:radial-gradient(ellipse 80% 40% at 50% 96%,rgba(255,170,90,.3),transparent 70%),linear-gradient(180deg,#fbf8f6 0%,#f3ebe7 100%)}
        .ny-slide__year{bottom:auto;top:30%;left:50%;transform:translateX(-50%);font-size:150px}
        .ny-slide__layout{display:flex;flex-direction:column;align-items:stretch;gap:8px;padding:24px 18px 0}
        .ny-slide__mast{margin-bottom:10px;font-size:9px;gap:7px}.ny-slide__mast strong{font-size:11px}
        .ny-slide__title{font-size:42px;margin-bottom:12px;max-width:80%}
        .ny-slide__timer{margin-bottom:14px}.ny-slide__timer span{min-width:54px;padding:7px 6px 6px}.ny-slide__timer b{font-size:20px}.ny-slide__timer em{font-size:18px}
        .ny-slide__actions{gap:6px 14px}.ny-slide__actions .tf-btn{padding:11px 16px;font-size:13px}
        .ny-slide__stage{flex:1;min-height:0}
        .ny-slide__stage .ny-slide__tag{display:none}.ny-slide__tag--mobile{display:flex!important;top:112px;left:auto;right:4px}
        .ny-slide__tag{width:92px;height:92px;border-radius:20px 50% 50% 50%}.ny-slide__tag b{font-size:28px}.ny-slide__tag small{font-size:8px}.ny-slide__tag-hole{top:10px;left:10px;width:9px;height:9px}.ny-slide__tag-bow{width:32px;height:22px}
        .ny-slide__products{grid-template-columns:repeat(3,minmax(0,1fr));gap:6px}.ny-slide__product--bavaria{display:flex}
        .ny-slide__product{padding-bottom:14px}.ny-slide__media{margin-bottom:-14px}.ny-slide__media img,.ny-slide__product--kaminy .ny-slide__media img{max-height:150px}
        .ny-slide__chip{padding:8px 7px;border-radius:12px}.ny-slide__chip strong{font-size:10px}.ny-slide__chip em{font-size:10px;padding:3px 6px}.ny-slide__from{font-size:9px}.ny-slide__from b{font-size:14px}
        .ny-slide__ball:nth-child(n+2){display:none}.ny-slide__ball{right:4%!important;--len:20px!important}
    }
    @media (prefers-reduced-motion: reduce){.ny-slide__flakes svg,.ny-slide__ball{animation:none}}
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
