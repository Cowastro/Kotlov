@php
    $limits = \App\Services\Shipping\YandexDeliveryTariffs::LIMITS;
    $selected = \App\Services\Shipping\YandexDeliveryTariffs::limit($tariff, $cargoType);
    $totals = \App\Services\Shipping\YandexDeliveryTariffs::totals($packages);
@endphp
<div class="space-y-3 text-sm">
    <div class="space-y-2">
        <p><strong>Курьер:</strong> до 10 кг, 80 × 50 × 50 см. {{ $limits['courier']['use'] }}</p>
        <p><strong>Экспресс:</strong> до 20 кг, 100 × 60 × 50 см. {{ $limits['express']['use'] }}</p>
        <p><strong>Грузовой:</strong> для котлов, печей, крупной техники и нескольких коробок. Выберите кузов по общему весу и габаритам в упаковке. Погрузка и подъём — отдельная опция, по умолчанию грузчиков нет.</p>
    </div>
    @if($tariff === 'cargo')
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead><tr class="border-b border-gray-200 dark:border-gray-700"><th class="p-2">Кузов</th><th class="p-2">Общий вес</th><th class="p-2">Д × Ш × В</th><th class="p-2">Объём по габаритам</th></tr></thead>
                <tbody>
                @foreach(['van', 'lcv_m', 'lcv_l'] as $key)
                    @php($limit = $limits[$key])
                    <tr class="border-b border-gray-200 dark:border-gray-700"><td class="p-2">{{ $limit['title'] }}{{ $key === $cargoType ? ' · выбран' : '' }}</td><td class="p-2">до {{ $limit['weight'] }} кг</td><td class="p-2 whitespace-nowrap">{{ implode(' × ', $limit['size']) }} см</td><td class="p-2">≈ {{ number_format(array_product($limit['size']) / 1000000, 2, ',', ' ') }} м³</td></tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <p class="text-gray-500 dark:text-gray-400">Для помощи одного работника Яндекс в Беларуси указывает место до 30 кг и сумму трёх сторон до 200 см. Погрузку тяжёлого котла или печи согласуйте заранее.</p>
    @endif
    <p><strong>Выбрано:</strong> {{ $selected['title'] }} — до {{ $selected['weight'] }} кг; {{ implode(' × ', $selected['size']) }} см; объём по габаритам ≈ {{ number_format(array_product($selected['size']) / 1000000, 2, ',', ' ') }} м³.</p>
    @if($totals['count'])
        <p><strong>Ваш груз:</strong> {{ $totals['count'] }} мест; {{ number_format($totals['weight'], 2, ',', ' ') }} кг; {{ number_format($totals['volume'], 3, ',', ' ') }} м³.</p>
    @endif
    @if($totals['weight'] > $selected['weight'] || $totals['volume'] > array_product($selected['size']) / 1000000)
        <p role="alert" class="font-medium text-danger-600 dark:text-danger-400">Выбранный тариф не подходит по общему весу или объёму. Выберите больший тариф или кузов.</p>
    @endif
    <p class="text-gray-500 dark:text-gray-400">Вес считается по всем местам с учётом количества, габариты — с упаковкой. Одного объёма недостаточно: каждое место должно помещаться по сторонам. Доступность, размещение и цену подтверждает Яндекс при расчёте; точное время доставки заранее не обещаем.</p>
</div>
