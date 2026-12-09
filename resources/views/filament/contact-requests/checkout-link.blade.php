@php
    $link = \App\Filament\Resources\ContactRequests\Actions\ContactCheckoutLinkActions::latest($getRecord());
    $offers = app(\App\Services\Crm\ContactCheckoutOffers::class);
@endphp
@if ($link)
<div style="display:grid;gap:.75rem;min-width:0;overflow-wrap:anywhere" x-data="{ copied: '' }">
    <p>{{ $link->product?->name }} · {{ $link->quantity }} шт. × {{ number_format((float) $link->retail_price, 2, '.', ' ') }} BYN</p>
    <p class="text-sm">До {{ $link->expires_at->timezone('Europe/Minsk')->format('d.m.Y H:i') }} (Минск). Заказ создаст клиент после подтверждения. Новая ссылка отменяет эту.</p>
    <a class="text-primary-600 underline" href="{{ $offers->url($link) }}" target="_blank" rel="noopener noreferrer">{{ $offers->url($link) }}</a>
    <p class="text-sm">{{ $offers->smsText($link) }}</p>
    <div style="display:flex;flex-wrap:wrap;gap:.5rem">
        <x-filament::button type="button" size="sm" color="gray" data-copy="{{ $offers->url($link) }}"
            x-on:click="navigator.clipboard.writeText($el.dataset.copy).then(() => copied = 'Ссылка скопирована')">Копировать ссылку</x-filament::button>
        <x-filament::button type="button" size="sm" color="gray" data-copy="{{ $offers->smsText($link) }}"
            x-on:click="navigator.clipboard.writeText($el.dataset.copy).then(() => copied = 'Текст скопирован')">Копировать текст SMS</x-filament::button>
        <span role="status" x-text="copied"></span>
    </div>
    <p class="text-xs text-gray-500">SMS отправляется только отдельной кнопкой с подтверждением, если канал настроен. Ответы на SMS здесь не принимаются.</p>
</div>
@endif
