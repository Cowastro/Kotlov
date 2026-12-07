<x-filament-panels::page>
    <x-filament::section heading="Подключение Яндекс Доставки">
        <p>{{ $connection['configured'] ?? false ? 'Токен сохранён. Проверьте доступ к тарифам по адресу забора.' : 'Откройте настройки подключения и сохраните API-токен и адрес склада.' }}</p>
        @if(filled($connection['address'] ?? null))
            <p class="mt-2">Адрес забора: {{ $connection['address'] }}</p>
        @endif
        <p class="mt-2 text-sm text-gray-500">Первый этап подключения. Проверка получает тарифы по адресу, не создаёт доставку и не вызывает курьера.</p>
        <div class="mt-4">
            <x-filament::button wire:click="checkConnection" wire:loading.attr="disabled" :disabled="! ($connection['configured'] ?? false)" icon="heroicon-o-signal">Проверить подключение</x-filament::button>
        </div>
        <div wire:loading wire:target="checkConnection" class="mt-2">Проверяем доступ к Яндекс Доставке…</div>
    </x-filament::section>
    @if($checkResult)
        <x-filament::section heading="Результат проверки">
            <p>Проверено {{ $checkResult['checked_at'] }}</p>
            @if($checkResult['tariffs'])
                <p class="mt-2">Доступные тарифы: {{ implode(', ', $checkResult['tariffs']) }}.</p>
            @elseif($checkResult['has_tariffs'])
                <p class="mt-2">Яндекс вернул тарифы. Их параметры уточним на этапе расчёта стоимости.</p>
            @else
                <p class="mt-2">Подключение работает, но для этого адреса Яндекс не вернул доступных тарифов. Проверьте адрес и условия кабинета.</p>
            @endif
            <p class="mt-2 text-sm text-gray-500">Стоимость конкретного маршрута будет доступна на следующем этапе подключения.</p>
        </x-filament::section>
    @endif
</x-filament-panels::page>
