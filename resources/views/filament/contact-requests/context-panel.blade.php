<div>
@if ($context['phone'] || $context['orders'])
    <div class="lead-phone-context" x-data="{ copied: false }" style="min-width:0;max-width:100%;display:grid;gap:.65rem;overflow-wrap:anywhere">
        @if ($context['phone'])
        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:.5rem">
            <strong>{{ $context['display'] }}</strong>
            <x-filament::button tag="a" :href="'tel:'.$context['phone']" size="sm" color="gray" icon="heroicon-o-phone">Позвонить</x-filament::button>
            <x-filament::button type="button" size="sm" color="gray"
                data-phone="{{ $context['phone'] }}"
                x-on:click="navigator.clipboard.writeText($el.dataset.phone).then(() => { copied = true; setTimeout(() => copied = false, 2000) }).catch(() => { copied = false })">
                <span x-text="copied ? 'Скопировано' : 'Копировать'">Копировать</span>
            </x-filament::button>
        </div>
        @endif
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,16rem),1fr));gap:.75rem;min-width:0">
            @foreach (['dialogs' => 'Связанные диалоги', 'orders' => 'Связанные заказы'] as $key => $title)
                <details style="min-width:0" @if ($key === 'orders' && $context[$key]) open @endif>
                    <summary class="text-sm font-semibold" style="cursor:pointer">{{ $title }} ({{ count($context[$key]) }}{{ $context[$key.'_more'] ? '+' : '' }})</summary>
                    <div class="text-xs text-gray-500" style="margin-top:.3rem">Совпадения по контакту — кандидаты. Записи не объединяются автоматически.</div>
                    <ul style="display:grid;gap:.4rem;margin-top:.4rem">
                        @forelse ($context[$key] as $entry)
                            <li>
                                <a class="text-sm text-primary-600 dark:text-primary-400 underline" href="{{ $entry['url'] }}">{{ $entry['label'] }}</a>
                                <div class="text-xs text-gray-500">{{ $entry['date'] }} · {{ $entry['status'] }} @if(isset($entry['basis'])) · {{ $entry['basis'] }} @endif</div>
                            </li>
                        @empty
                            <li class="text-sm text-gray-500">Доступных совпадений нет.</li>
                        @endforelse
                    </ul>
                    @if ($context[$key.'_more'])
                        <p class="text-xs text-gray-500">Показаны последние 20 совпадений, включая историю.</p>
                    @endif
                </details>
            @endforeach
        </div>
    </div>
@endif
    <button type="button" class="text-xs underline" wire:click="$refresh">Обновить связи</button>
</div>
