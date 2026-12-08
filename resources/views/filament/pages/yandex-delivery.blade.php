<x-filament-panels::page>
    <div><x-filament::button tag="a" :href="\App\Filament\Resources\YandexShipments\YandexShipmentResource::getUrl()" icon="heroicon-o-truck">Заявки и расчёт Яндекс Доставки</x-filament::button></div>
    <x-filament::section heading="Подключение Яндекс Доставки">
        <p>{{ $connection['configured'] ?? false ? 'Токен сохранён. Проверьте доступ к тарифам по адресу забора.' : 'Откройте настройки подключения и сохраните API-токен.' }}</p>
        <div class="mt-4 max-w-xl">
            <label for="yandex-pickup-point" class="mb-2 block font-medium">Откуда забрать товар</label>
            <x-filament::input.wrapper>
                <x-filament::input.select id="yandex-pickup-point" wire:model.live="pickupPoint" wire:loading.attr="disabled">
                    @foreach(\App\Services\Shipping\YandexDeliverySettings::PICKUP_POINTS as $key => $point)
                        <option value="{{ $key }}">{{ $point['name'] }} — {{ $point['address'] }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            @error('pickup_point')<p class="mt-2 text-sm text-danger-600">{{ $message }}</p>@enderror
            <p class="mt-2 text-sm text-gray-500">Адрес и телефон подставляются автоматически. Выбор сохраняется.</p>
        </div>
        <p class="mt-3">Адрес забора: {{ $connection['address'] }}</p>
        <p class="mt-2">Телефон {{ $connection['pickup_point'] === 'warehouse' ? 'склада' : 'офиса' }}: <a href="tel:{{ $connection['phone'] }}">{{ $connection['phone'] }}</a></p>
        <p class="mt-2 text-sm text-gray-500">Проверка получает тарифы по адресу, не создаёт доставку и не вызывает курьера. Для расчёта и оформления откройте заявки Яндекс Доставки.</p>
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
            <p class="mt-2 text-sm text-gray-500">Стоимость конкретного маршрута рассчитывается в заявке из заказа CRM.</p>
        </x-filament::section>
    @endif
</x-filament-panels::page>
