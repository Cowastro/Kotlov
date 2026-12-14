@php($context = $getLivewire()->relatedOrdersFor($getRecord()))
<div class="fi-ta-text-item min-w-40 max-w-64 px-3 py-2 text-sm" style="min-width:10rem;max-width:16rem;white-space:normal;overflow-wrap:anywhere" x-on:click.stop>
    @forelse (array_slice($context['orders'], 0, 3) as $order)
        <div class="mb-1">
            <x-filament::link :href="$order['url']" :title="$order['basis'].' · '.$order['date']" target="_blank" rel="noopener noreferrer">{{ $order['label'] }}</x-filament::link>
            <div class="text-xs text-gray-500 dark:text-gray-400">{{ $order['status'] }} · {{ $order['basis'] === 'Привязан к обращению' ? 'Привязан' : ($order['basis'] === 'Совпадение по телефону' ? 'По телефону' : 'По email') }}</div>
        </div>
    @empty
        <span class="text-gray-500">—</span>
    @endforelse
    @if (count($context['orders']) > 3 || $context['orders_more'])
        <x-filament::link :href="\App\Filament\Resources\ContactRequests\ContactRequestResource::getUrl('view', ['record' => $getRecord()], panel: 'admin')" size="sm">Все заказы в обращении</x-filament::link>
    @endif
</div>
