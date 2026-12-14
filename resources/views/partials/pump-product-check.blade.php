<aside class="pump-check" aria-labelledby="pump-check-title" data-pump-product-check data-product-id="{{ $product->id }}">
    <div class="pump-check__header">
        <svg class="pump-check__icon" viewBox="0 0 40 40" fill="none" aria-hidden="true"><path d="M8 5v27h27M4 10l4-5 4 5m18 18 5 4-5 4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/><circle cx="23" cy="17" r="6" stroke="currentColor" stroke-width="1.7"/><path d="M23 7v5m0 10v5M13 17h5m10 0h5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
        <div><p class="pump-check__eyebrow">Инженерный подбор KOTLOV</p><h2 id="pump-check-title">{{ $pumpProductCheck['ready'] ? 'Хватит ли напора для вашей системы?' : 'Выберите насос под вашу систему' }}</h2></div>
    </div>
    @if($pumpProductCheck['ready'])
        <p class="pump-check__description">Задайте расход и напор — увидите вашу рабочую точку на графике этого насоса и запас напора.</p>
        <ul class="pump-check__benefits"><li>График этой модели</li><li>Запас напора</li><li>Лист расчёта PDF</li></ul>
    @elseif($pumpProductCheck['has_graph'])
        <p class="pump-check__description">Откройте график и документы этой модели, задайте расход и напор и сравните варианты. Числовая проверка этого графика пока недоступна.</p>
    @else
        <p class="pump-check__description">Задайте нужные расход и напор и сравните насосы по рабочей точке. Для этой модели расчётной кривой пока нет.</p>
    @endif
    <script type="application/json" data-pump-evidence>@json($pumpProductCheck['evidence'] ?? [])</script>
    <script type="application/json" data-pump-speeds>@json($pumpProductCheck['speeds'] ?? [])</script>
    <div class="pump-check__cta">
        <div class="pump-check__last" data-pump-last-result hidden aria-live="polite">
            <span class="pump-check__last-caption">Последняя проверка</span>
            <span class="pump-check__last-point" data-pump-last-point></span>
            <span class="pump-check__last-status" data-pump-last-status></span>
        </div>
    <a class="pump-check__action" href="{{ $pumpProductCheck['url'] }}" aria-label="{{ $pumpProductCheck['ready'] ? 'Проверить рабочую точку' : ($pumpProductCheck['has_graph'] ? 'Открыть график и подбор' : 'Подобрать по расходу и напору') }}"><span class="pump-check__action-full">{{ $pumpProductCheck['ready'] ? 'Проверить рабочую точку' : ($pumpProductCheck['has_graph'] ? 'Открыть график и подбор' : 'Подобрать по расходу и напору') }}</span><span class="pump-check__action-mobile" aria-hidden="true">{{ $pumpProductCheck['ready'] ? 'Проверить' : ($pumpProductCheck['has_graph'] ? 'График' : 'Подобрать') }}</span><span class="pump-check__arrow" aria-hidden="true">→</span></a>
    </div>
    <a class="pump-check__help" href="{{ $pumpProductCheck['help_url'] }}">{{ $pumpProductCheck['help_label'] }} <span aria-hidden="true">↗</span></a>
</aside>
