@php
    $order = $getRecord();
    $application = $order->finshopApplication;
    $enabled = app(\App\Services\Orders\FinshopPortal::class)->enabled();
    $number = $application?->number ?? $order->finshop_submission_number;
@endphp
<div class="space-y-2 text-sm">
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
        <x-filament::badge :color="$application?->sync_error ? 'warning' : 'gray'">
            {{ $number ? \App\Services\Orders\FinshopOrderQueue::status($order) : 'Заявка не привязана' }}
        </x-filament::badge>
        <x-filament::link :href="$number ? \App\Models\FinshopApplication::detailsUrl($number) : \App\Models\FinshopApplication::PORTAL_LIST" target="_blank" rel="noopener noreferrer">
            {{ $number ? '№ '.$number : 'Открыть Finshop' }}
        </x-filament::link>
        <span>{{ number_format((float) ($application?->amount ?? $order->total), 2, ',', ' ') }} BYN</span>
    </div>
    @if ($application)
        <p class="text-gray-500">
            Проверено {{ $application->checked_at->timezone('Europe/Minsk')->format('d.m.Y H:i') }} (Минск)
            @if ($application->hasPositiveStatus())
                · Автопроверка завершена
            @endif
        </p>
    @endif
    @if ($application?->sync_error)
        <p class="text-warning-600">{{ $application->sync_error }}</p>
    @elseif (! $enabled)
        @if (\App\Filament\Pages\FinshopSettings::canAccess())
            <x-filament::link :href="\App\Filament\Pages\FinshopSettings::getUrl()">Подключить Finshop</x-filament::link>
        @else
            <p class="text-gray-500">Синхронизацию включает администратор.</p>
        @endif
    @endif
</div>
