@php($context = \App\Support\ContactRequestProductContext::for($getRecord()))

<div class="fi-ta-text-item min-w-40 max-w-72 px-3 py-2 text-sm" style="display:flex;align-items:center;gap:8px">
    @if($context['product']?->main_image)
        <img src="{{ $context['product']->image_url }}" alt="" width="32" height="32"
            loading="lazy" decoding="async" style="width:32px;height:32px;flex-shrink:0;border-radius:4px;object-fit:contain">
    @endif

    @if($context['url'])
        <x-filament::link :href="$context['url']" target="_blank" rel="noopener noreferrer" icon="heroicon-o-arrow-top-right-on-square" icon-position="after">
            {{ $context['name'] ?: 'Страница обращения' }}
        </x-filament::link>
    @else
        {{ $context['name'] ?: '—' }}
    @endif
</div>
