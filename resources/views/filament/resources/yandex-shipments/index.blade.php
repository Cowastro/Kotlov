<x-filament-panels::page>
    <div role="tablist" aria-label="Яндекс Доставка" class="flex flex-wrap gap-2">
        <x-filament::button role="tab" :aria-selected="$screen === 'calculator' ? 'true' : 'false'" :color="$screen === 'calculator' ? 'primary' : 'gray'" wire:click="showScreen('calculator')" icon="heroicon-o-calculator">Быстрый расчёт</x-filament::button>
        <x-filament::button role="tab" :aria-selected="$screen === 'history' ? 'true' : 'false'" :color="$screen === 'history' ? 'primary' : 'gray'" wire:click="showScreen('history')" icon="heroicon-o-clipboard-document-list">Расчёты и заявки</x-filament::button>
    </div>
    @if($screen === 'calculator')
        {{ $this->calculatorForm }}
        <div class="flex flex-wrap items-center gap-3">
            <x-filament::button wire:click="calculate" wire:loading.attr="disabled" icon="heroicon-o-calculator">Рассчитать стоимость</x-filament::button>
            <span class="text-sm text-gray-500 dark:text-gray-400">Это только расчёт: заявку не создаём, курьера не вызываем.</span>
        </div>
        <div wire:loading wire:target="calculate">Получаем предварительную цену…</div>
        @if($quickQuote)
            <x-filament::section heading="Предварительная стоимость">
                <div class="text-3xl font-bold">{{ number_format((float) $quickQuote['price'], 2, ',', ' ') }} BYN</div>
                <p class="mt-2">{{ \App\Services\Shipping\YandexDeliverySettings::PICKUP_POINTS[$quickQuote['input']['pickup_point']]['address'] }} → {{ $quickQuote['input']['destination'] }}</p>
                <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">Заявка не создана. Для отправки выберите заказ, проверьте данные и отдельно подтвердите создание заявки. Доставку оплачиваем мы; товар должен быть оплачен заранее.</p>
                <div class="mt-4">{{ $this->prepareOrderAction }}</div>
            </x-filament::section>
        @endif
    @else
        <p class="text-sm text-gray-500 dark:text-gray-400">«Расчёт» — цена для заказа, доставка ещё не оформлена. «Заявка» — уже создана у Яндекса; её текущий этап указан в таблице.</p>
        {{ $this->table }}
    @endif
    {{-- On a table page the table renders the action modals; the calculator screen has no table. --}}
    @if($screen !== 'history')
        <x-filament-actions::modals />
    @endif
</x-filament-panels::page>
