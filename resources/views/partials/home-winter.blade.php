<section class="kt-winter" aria-labelledby="kt-winter-title">
    <input type="checkbox" class="kt-winter-stop" id="kt-winter-stop" aria-label="Приостановить анимацию">
    <label for="kt-winter-stop" title="Анимация"></label>
    <div class="kt-winter-scene" aria-hidden="true">
        <img src="{{ asset('img/banners/kotlov-winter.webp') }}" width="1936" height="812" alt="" fetchpriority="high">
        <div class="kt-winter-fire"></div>
        @foreach ([[12.9,7], [8.6,40], [16,54], [12,69], [5,55], [25,31], [39,26], [93,16], [96,24]] as [$x, $y])
            <i style="left:{{ $x }}%;top:{{ $y }}%;animation-delay:-{{ $loop->index * .53 }}s"></i>
        @endforeach
        <div class="kt-winter-snow"></div>
    </div>
    <div class="kt-winter-copy">
        <div class="kt-winter-year">✦ &nbsp; 2027 &nbsp; ✦</div>
        <h2 id="kt-winter-title">
            @if ($winterDate < '2027-01-01')
                <small>С наступающим</small>
            @endif
            {{ $winterDate < '2027-01-01' ? 'Новым' : 'С Новым' }} годом<br><em>и Рождеством!</em>
        </h2>
        <p>Дорогие клиенты и партнёры, спасибо,<br>что доверяете нам тепло ваших домов.</p>
        <p>Пусть в новом году за одним столом<br>чаще собираются все, кого вы любите.</p>
        <div class="kt-winter-sign">С теплом, команда <strong>KOTLOV.BY</strong></div>
    </div>
</section>
