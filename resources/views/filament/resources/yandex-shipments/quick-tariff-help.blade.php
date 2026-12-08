@php
    $selected = \App\Services\Shipping\YandexDeliveryTariffs::limit($tariff, $cargoType);
    $totals = \App\Services\Shipping\YandexDeliveryTariffs::totals($packages);
@endphp
<div class="space-y-2 text-sm">
    <p><strong>{{ $selected['title'] }}:</strong> до {{ $selected['weight'] }} кг; {{ implode(' × ', $selected['size']) }} см. {{ $selected['use'] ?? 'Для крупного и тяжёлого груза. Погрузка и подъём — отдельная опция.' }}</p>
    @if($totals['weight'] > 0)
        <p>Ваш груз: {{ $totals['count'] }} мест · {{ number_format($totals['weight'], 2, ',', ' ') }} кг · {{ number_format($totals['volume'], 3, ',', ' ') }} м³.</p>
    @endif
    @if($totals['weight'] > $selected['weight'] || $totals['volume'] > array_product($selected['size']) / 1000000)
        <p role="alert" class="font-medium text-danger-600 dark:text-danger-400">Выберите больший тариф или кузов: превышен общий вес или объём.</p>
    @endif
    <details>
        <summary class="cursor-pointer font-medium">Сравнить тарифы, габариты и объём</summary>
        <div class="mt-3">@include('filament.resources.yandex-shipments.tariff-help')</div>
    </details>
</div>
