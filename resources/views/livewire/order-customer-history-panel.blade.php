<div>
    @if ($context['allowed'])
        <p class="mb-3 text-xs text-gray-500 dark:text-gray-400">Привязки к заказу и совпадения по контакту показаны отдельно. Записи не объединяются автоматически.</p>
        <div class="grid gap-4 md:grid-cols-2" style="min-width:0;overflow-wrap:anywhere">
            @foreach (['requests' => 'Обращения и диалоги', 'mail' => 'Почта'] as $key => $title)
                <div style="min-width:0">
                    <h3 class="font-semibold mb-2">{{ $title }}</h3>
                    <ul class="space-y-3">
                        @forelse ($context[$key]['entries'] as $entry)
                            <li>
                                <x-filament::link :href="$entry['url']" target="_blank" rel="noopener noreferrer" style="max-width:100%;white-space:normal">{{ $entry['label'] }}</x-filament::link>
                                <div class="text-xs text-gray-500 dark:text-gray-400">{{ $entry['date'] }} · {{ $entry['status'] }}</div>
                                <div class="text-xs {{ $entry['explicit'] ? 'text-primary-600 dark:text-primary-400' : 'text-gray-500 dark:text-gray-400' }}">{{ $entry['basis'] }}@if($entry['other_order']) · Есть привязка к другому заказу@endif</div>
                            </li>
                        @empty
                            <li class="text-sm text-gray-500">Доступных записей не найдено.</li>
                        @endforelse
                    </ul>
                    @if ($context[$key]['more'])<p class="mt-2 text-xs text-gray-500">Показаны последние 20 доступных записей.</p>@endif
                </div>
            @endforeach
        </div>
        <button type="button" class="mt-3 text-xs underline" wire:click="$refresh">Обновить историю</button>
    @endif
</div>
