@php($context = \App\Support\ContactRequestProductContext::for($getRecord()))

<div class="fi-ta-text-item min-w-40 max-w-72 px-3 py-2 text-sm">
    @if($context['url'])
        <x-filament::link :href="$context['url']" target="_blank" rel="noopener noreferrer" icon="heroicon-o-arrow-top-right-on-square" icon-position="after">
            {{ $context['name'] ?: 'Страница обращения' }}
        </x-filament::link>
    @else
        {{ $context['name'] ?: '—' }}
    @endif
</div>
