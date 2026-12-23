<div class="crm-mail-queue">
    <nav class="crm-mail-queue__nav" aria-label="Разделы почты">
        @foreach ($workTabs as $key)
            @php($tab = $tabs[$key])
            <x-filament::button
                size="sm"
                :color="$this->activeTab === $key ? 'primary' : 'gray'"
                :outlined="$this->activeTab !== $key"
                :icon="$tab->getIcon()"
                :aria-current="$this->activeTab === $key ? 'page' : 'false'"
                wire:click="selectMailTab('{{ $key }}')"
            >
                {{ $tab->getLabel() }}
                @if ($key === 'unread')
                    <x-filament::badge :color="$tab->getBadgeColor()">{{ $tab->getBadge() ?? 0 }}</x-filament::badge>
                @elseif (in_array($key, ['needs_response', 'my_work'], true) && $tab->getBadge())
                    <x-filament::badge :color="$tab->getBadgeColor()">{{ $tab->getBadge() }}</x-filament::badge>
                @endif
            </x-filament::button>
        @endforeach

        <x-filament::button
            size="sm"
            :color="$this->showsClientsAwaitingReply() ? 'danger' : 'gray'"
            :outlined="! $this->showsClientsAwaitingReply()"
            icon="heroicon-o-user-group"
            :aria-pressed="$this->showsClientsAwaitingReply() ? 'true' : 'false'"
            wire:click="toggleClientsAwaitingReply"
            title="Входящие запросы клиентов за сегодня и вчера (Минск), на которые ещё не ответили клиенту"
        >
            Клиенты ждут ответа · сегодня и вчера
            @if ($clientsWaiting = $this->clientsAwaitingReplyCount())
                <x-filament::badge color="danger">{{ $clientsWaiting }}</x-filament::badge>
            @endif
        </x-filament::button>

        <div class="crm-mail-queue__folders">
            <x-filament::input.wrapper>
                <x-filament::input.select aria-label="Папки и подборки" wire:key="mail-folder-{{ $this->activeTab }}" wire:change="selectMailTab($event.target.value)">
                    <option value="" disabled @selected(in_array($this->activeTab, $workTabs, true))>Папки и подборки</option>
                    @foreach (array_diff_key($tabs, array_flip($workTabs)) as $key => $tab)
                        <option value="{{ $key }}" @selected($this->activeTab === $key)>{{ $tab->getLabel() }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </div>
    </nav>

    @if ($this->showsClientsAwaitingReply())
        <p class="crm-mail-queue__hint">Клиенты, написавшие сегодня или вчера (по Минску), которым ещё не ответили. Сверху — просроченный или ближайший срок, дальше — кто дольше ждёт. Спам, предложения услуг (в том числе «предоставляем / оказываем / предлагаем … услуги»), прайсы, закрытые и 21vek не показываются. Исходящее без адресатов ответом не считается: такая ветка остаётся с пометкой «Проверить».</p>
    @elseif ($this->activeTab === 'needs_response')
        <p class="crm-mail-queue__hint">Сверху — те, кто дольше ждёт ответа. Красным отмечены обращения без ответственного. Напоминания — в разделе «Нужен контроль».</p>
    @endif

    <details class="crm-mail-queue__health">
        <summary>Состояние синхронизации</summary>
        <div>
            @livewire(\App\Filament\Widgets\CrmMailHealthOverview::class, ['lazy' => true], key('mail-queue-health'))
        </div>
    </details>
</div>
