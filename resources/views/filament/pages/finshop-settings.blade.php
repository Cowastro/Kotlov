<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Синхронизация заявок</x-slot>
        @if (app(\App\Services\Orders\FinshopPortal::class)->enabled())
            <x-filament::badge color="success">Включена</x-filament::badge>
        @else
            <x-filament::badge color="gray">Отключена</x-filament::badge>
        @endif
        <p class="mt-3 text-sm">После подключения привяжите существующую заявку Finshop в карточке заказа с рассрочкой.</p>
    </x-filament::section>
</x-filament-panels::page>
