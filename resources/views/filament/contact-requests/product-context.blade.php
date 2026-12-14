@php($context = \App\Support\ContactRequestProductContext::for($getRecord()))

<div class="flex flex-wrap items-start gap-4">
    @if($context['product']?->main_image)
        <img src="{{ $context['product']->image_url }}" alt="" class="h-16 w-16 shrink-0 rounded-lg object-contain">
    @endif
    <div class="min-w-0 space-y-2">
        <div class="flex flex-wrap items-center gap-2 text-sm text-gray-600 dark:text-gray-400">
            Источник обращения
            <x-filament::badge color="info">{{ $getRecord()->channelLabel() }}</x-filament::badge>
        </div>
        <p class="break-words text-base font-semibold">
            {{ $context['name'] ?: 'Товар не указан' }}
        </p>
        @if($context['url'])
            <x-filament::link :href="$context['url']" target="_blank" rel="noopener noreferrer" icon="heroicon-o-arrow-top-right-on-square" icon-position="after">
                {{ $context['name'] ? 'Открыть товар на сайте' : 'Открыть страницу обращения' }}
            </x-filament::link>
        @endif
    </div>
</div>
