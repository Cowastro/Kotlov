@php
    $order = $getRecord();
    $stages = \App\Models\Order::DEAL_STAGES;
    $history = $order->dealStageHistory();
    $compactLabels = ['received' => 'Принят', 'contacted' => 'Проверка', 'agreed' => 'Обработка',
        'processing' => 'Сборка', 'handover' => 'Доставка', 'completed' => 'Получен'];
    if ($order->delivery_type === 'pickup') {
        $stages['handover'] = $compactLabels['handover'] = 'Самовывоз';
    }
    $mobileLabels = $compactLabels;
    $currentIndex = array_search($order->effectiveDealStage(), array_keys($stages), true);
    $active = $order->dealIsActive();
    $completed = $order->effectiveDealStage() === 'completed' && $order->status !== 'cancelled';
    $manualControl = $active && ! $order->hasAutomaticDealControl();
    $overdue = $manualControl && $order->deal_control_at?->isPast();
    $today = $manualControl && $order->deal_control_at?->timezone('Europe/Minsk')->isToday();
    $isTable ??= false;
    $isAttention ??= false;
    $canSelectStage = $isTable && $active && ! \App\Services\Orders\OrderWorkflow::managedBy1c($order);
    $controlLabel = $order->dealControlLabel();
    if (! $isTable && $manualControl && ! $order->deal_control_at) {
        $controlLabel = 'Срок контроля не назначен';
    }
    $context = $isTable ? ['table' => true, 'recordKey' => (string) $order->getKey()] : [];
    $preparingDelivery = ($nextAction ?? null)?->getName() === 'prepareOrderDelivery';
    $checkingFinshop = ($nextAction ?? null)?->getName() === 'manageFinshopApplication';
    $creatingFinshop = ($nextAction ?? null)?->getName() === 'createFinshopApplication';
    $readyForExecution = ! $isTable && $order->status === 'confirmed'
        && ($nextAction ?? null)?->getName() === 'advanceWorkflow'
        && app(\App\Services\Orders\OrderWorkflow::class)->blocker($order) === null;
    $showFinshop = $isTable && \App\Models\FinshopApplication::supports($order);
@endphp
<section class="order-deal {{ $isTable ? 'order-deal--compact' : 'order-deal--full' }}"
    wire:key="order-deal-layout-v4-{{ $order->getKey() }}-{{ $isAttention ? 'attention' : ($isTable ? 'table' : 'card') }}-{{ $order->effectiveDealStage() }}"
    style="display:block;flex:none;{{ $isTable && ! $isAttention ? 'width:384px;min-width:384px;max-width:384px;' : 'width:100%;min-width:0;' }}">
    <div class="order-deal__heading">
        <strong title="Исполнение заказа · {{ \App\Models\Order::STATUSES[$order->status] ?? $order->status }}">{{ $order->status === 'cancelled' ? 'Закрыт с причиной' : $stages[$order->effectiveDealStage()] }}</strong>
        @if ($showFinshop)
            <a href="{{ \App\Filament\Resources\Orders\OrderResource::getUrl('view', ['record' => $order]) }}#order-finshop"
                class="order-finshop-badge">
                @include('filament.resources.orders.finshop-badge', ['order' => $order])
            </a>
        @endif
        @unless ($isAttention || $order->status === 'cancelled')
            <span>{{ $currentIndex + 1 }} / {{ count($stages) }}</span>
        @endunless
    </div>
    @unless ($isAttention || $order->status === 'cancelled')
    <div class="order-deal__track" aria-label="Этапы сделки"
        style="display:grid;grid-template-columns:repeat(6,minmax(0,1fr));width:100%;gap:4px;">
        @foreach ($stages as $key => $label)
            @php
                $event = $history[$key] ?? null;
                $hint = $label;
                if ($event) {
                    $author = $event->user?->name ?: ($event->user_id ? 'Пользователь удалён' : 'Система');
                    $hint .= "\n".$author."\n".$event->created_at->timezone('Europe/Minsk')->format('d.m.Y H:i').' (Минск)';
                } elseif ($key === 'received' && $order->created_at) {
                    $hint .= "\n".$order->created_at->timezone('Europe/Minsk')->format('d.m.Y H:i').' (Минск)'
                        ."\nАвтор создания не зафиксирован";
                } else {
                    $hint .= "\nПереход отдельно не отмечен в истории";
                }
            @endphp
            <button type="button"
                class="order-deal__step {{ $loop->index < $currentIndex || $completed ? 'is-done' : '' }} {{ $loop->index === $currentIndex && ! $completed ? 'is-current' : '' }}"
                @disabled(! $canSelectStage || $loop->index < $currentIndex || $loop->index > $currentIndex + 1)
                @if ($canSelectStage && $loop->index >= $currentIndex && $loop->index <= $currentIndex + 1) wire:click.stop="mountAction('manageDeal', @js(['stage' => $key]), @js($context))" @endif
                title="{{ $hint }}"
                aria-label="{{ $label }}"
                aria-description="{{ $hint }}"
                @if ($loop->index === $currentIndex) aria-current="step" @endif>
                <span class="order-deal__bar"></span>
                @if ($isTable)
                    <span class="order-deal__step-label">{{ $compactLabels[$key] }}</span>
                @else
                    <span class="order-deal__step-label order-deal__step-label--long">{{ $label }}</span>
                    <span class="order-deal__step-label order-deal__step-label--short">{{ $mobileLabels[$key] }}</span>
                @endif
            </button>
        @endforeach
    </div>
    @endunless
    <div class="order-deal__control {{ $overdue ? 'is-overdue' : ($today ? 'is-today' : '') }}">
        <span>{{ $controlLabel }}</span>
        @if ($manualControl)
            <button type="button" title="Изменить следующий шаг и срок контроля"
                wire:click.stop="mountAction('manageDeal', {}, @js($context))">Изменить</button>
        @endif
    </div>
    @if (! $isTable)
        <div class="order-deal__next" @if ($openQueueNextStep ?? false) wire:init="openQueueNextStep" @endif>
            <strong>Следующий шаг</strong>
            @if (isset($fulfillmentStep))
                @php
                    $item = $fulfillmentStep['item'];
                    $shortage = $fulfillmentStep['message'];
                    $knownSupplier = $item->fulfillment_supplier_name ?: $item->fulfillmentSupplier?->name
                        ?: data_get($item->current_availability, 'supplier_name') ?: $item->supplyContext()['supplier_name'];
                @endphp
                <p><strong>{{ $item->product_name }}{{ $item->product_sku ? ' · '.$item->product_sku : '' }}</strong></p>
                <p>{{ $shortage ?? ($knownSupplier ? 'Уточните наличие у поставщика '.$knownSupplier.'.' : 'Для этой позиции нужно назначить поставщика.') }}</p>
                @if ($fulfillmentStep['count'] > 1)
                    <p>Позиций, требующих внимания: {{ $fulfillmentStep['count'] }}</p>
                @endif
                <x-filament::button type="button" size="sm" :color="$shortage ? 'warning' : 'primary'"
                    data-order-next-action="openNextFulfillmentStep" wire:click="openNextFulfillmentStep">
                    {{ $shortage ? 'Проверить исполнение' : ($knownSupplier ? 'Уточнить наличие' : 'Назначить поставщика') }}
                </x-filament::button>
            @elseif (isset($catalogStep))
                <p>{{ $order->availabilityConfirmedForAllItems() ? 'Наличие подтверждено.' : 'Товар заказан у поставщика.' }} {{ $catalogStep['waiting'] ? 'Карточка создаётся в 1С. Дождитесь завершения.' : 'Следующий шаг — привязать товар к 1С или создать карточку.' }}</p>
                <p><strong>{{ $catalogStep['item']->product_name }}</strong></p>
                <x-filament::button type="button" size="sm" icon="heroicon-o-plus-circle"
                    data-order-next-action="openNextCatalogStep" wire:click="openNextCatalogStep">
                    {{ $catalogStep['waiting'] ? 'Проверить создание карточки' : 'Привязать или создать товар в 1С' }}
                </x-filament::button>
            @elseif (($nextAction ?? null)?->getName() === 'recordSupplierEmailResponse' && isset($supplierReply))
                <p>Ждём ответ от {{ $supplierReply->supplier_name }} по заявке {{ $supplierReply->number }}.</p>
                @if ($supplierReply->items->isNotEmpty())
                    <p>{{ $supplierReply->items->map(fn ($item) => $item->product_name.($item->product_sku ? ' · '.$item->product_sku : ''))->join(', ') }}</p>
                @endif
                <x-filament::button type="button" size="sm" icon="heroicon-o-inbox-arrow-down"
                    wire:click="mountAction('recordSupplierEmailResponse', { supplierOrderRequestId: {{ $supplierReply->id }} })">
                    Зафиксировать ответ поставщика
                </x-filament::button>
            @elseif ($creatingFinshop)
                <p>Проверьте данные заявки перед отправкой в Finshop.</p>
            @elseif ($checkingFinshop)
                @if ($order->finshopApplication?->hasPositiveStatus())
                    <p>Finshop дал положительный результат. Сверьте условия выдачи.</p>
                  @elseif (! $order->finshopApplication && $order->finshop_submission_number)
                      <p>Проверьте, появилась ли заявка в Finshop.</p>
                @else
                    <p>{{ $order->finshopApplication ? 'Ожидаем результат Finshop.' : 'Привяжите существующую заявку на рассрочку.' }}</p>
                @endif
            @elseif (($nextAction ?? null)?->getName() === 'onecSupplierOrders')
                <p>Проверьте поставщиков и договоры, затем отправьте заказы поставщикам в 1С.</p>
            @elseif (! $readyForExecution)
                <p>{{ $order->workflowNextStep() }}</p>
            @endif
            @if (! isset($fulfillmentStep) && ! isset($catalogStep) && isset($nextAction) && $nextAction->getName() !== 'recordSupplierEmailResponse')
                <x-filament::button type="button" size="sm" :icon="$nextAction->getIcon()"
                    data-order-next-action="{{ $nextAction->getName() }}"
                    wire:click="mountAction('{{ $nextAction->getName() }}')">
                    {{ $nextAction->getLabel() }}
                </x-filament::button>
            @endif
            @unless ($readyForExecution)
            <div @if (collect($supplierOrderStatuses ?? [])->contains('pending', true)) wire:poll.15s.visible="refreshSupplierOrderStatus" @endif>
            @foreach (collect($supplierOrderStatuses ?? [])->reject(fn ($status) => $status['posted']) as $supplierOrderStatus)
                <p><x-filament::badge :color="$supplierOrderStatus['posted'] ? 'success' : 'gray'">
                    {{ $supplierOrderStatus['label'] }}
                </x-filament::badge></p>
            @endforeach
            </div>
            @if (! isset($fulfillmentStep) && ! isset($catalogStep) && ! $order->needsFulfillmentConfirmation() && ! $preparingDelivery && ! $checkingFinshop && ! $creatingFinshop && ! empty($onecHint) && ! str_contains($order->workflowNextStep(), $onecHint))
                <p>{{ $onecHint }}</p>
            @endif
            @endunless
            @if (isset($labelAction))
                @php
                    $trackingNumber = $order->evropochta_tracking_number;
                    $labelStatus = app(\App\Services\Shipping\Evropochta::class)->labelStatus($trackingNumber, 'thermal');
                    $labelReady = $labelStatus === \App\Services\Shipping\Evropochta::LABEL_READY;
                @endphp
                <div class="mt-2 flex flex-wrap items-center gap-2"
                    wire:key="evropochta-label-{{ $order->getKey() }}-{{ $trackingNumber }}"
                    @unless ($labelReady)
                        wire:init="refreshEvropochtaLabelStatus"
                        wire:poll.30s.visible="refreshEvropochtaLabelStatus"
                    @endunless>
                    <span>Трек-номер Европочты <strong>{{ $trackingNumber }}</strong></span>
                    @if ($labelReady)
                        <x-filament::button tag="a" size="sm" color="gray" :href="$labelAction->getUrl()"
                            target="_blank" rel="noopener" icon="heroicon-o-printer">
                            Распечатать этикетку
                        </x-filament::button>
                    @else
                        <span role="status" class="text-gray-500 dark:text-gray-400">{{ match ($labelStatus) {
                            \App\Services\Shipping\Evropochta::LABEL_PENDING => 'Этикетка ещё готовится',
                            \App\Services\Shipping\Evropochta::LABEL_UNAVAILABLE => 'Этикетка временно недоступна',
                            default => 'Проверяем готовность этикетки',
                        } }}</span>
                    @endif
                </div>
            @endif
            @if ($manualControl && filled($order->deal_next_action))
                <p class="text-gray-500 dark:text-gray-400">{{ $order->deal_next_action }}</p>
            @endif
        </div>
    @elseif ($manualControl && filled($order->deal_next_action))
        <div class="order-deal__next" title="{{ $order->deal_next_action }}">{{ $order->deal_next_action }}</div>
    @endif
    @if (isset($queueShortcut))
        <div class="mt-1 flex flex-wrap items-center gap-2">
            <x-filament::button tag="a" size="xs" :href="$queueShortcut['url']" data-order-queue-next-step>
                {{ $queueShortcut['label'] }}
            </x-filament::button>
            @if ($queueShortcut['count'] > 1)
                <span title="Позиций, требующих внимания">Позиций: {{ $queueShortcut['count'] }}</span>
            @endif
        </div>
    @endif
    @if ($showFinshop)
        <div>
            <a href="{{ \App\Services\Orders\FinshopOrderQueue::orderUrl($order) }}"
                class="order-finshop-action">{{ \App\Services\Orders\FinshopOrderQueue::next($order) }}</a>
        </div>
    @endif
    @foreach ($queueWaitReasons ?? [] as $reason)
        <p class="text-xs text-gray-600 dark:text-gray-300" data-order-queue-wait>
            {{ $reason['label'] }}
            @if (isset($reason['url']))
                <a href="{{ $reason['url'] }}" class="underline">{{ $reason['link'] }}</a>
            @endif
        </p>
    @endforeach
    <div class="order-deal__facts">
        @if ($isTable)
            <span title="Ответственный менеджер">{{ $order->manager?->name ?: ($order->assigned_to ?: 'Без ответственного') }}</span>
            <span class="order-deal__fulfillment-status">{{ \App\Models\Order::STATUSES[$order->status] ?? $order->status }}</span>
        @endif
        @unless ($isAttention || $order->status === 'cancelled')
            <span title="Позиции с зафиксированным решением менеджера; остаток поставщика показывается отдельно">Проверено менеджером {{ $order->items->whereNotNull('fulfillment_confirmed_at')->count() }}/{{ $order->items->count() }}</span>
        @endunless
        @if ($isTable)
            <span @class(['order-payment-confirmed' => $order->payment_status === 'paid'])>{{ $order->payment_status === 'paid' ? '✓ Оплачен' : $order->paymentStatusLabel() }}</span>
        @endif
        @if (! $isAttention && $order->managementSummary()['problem_count'] > 0)
            <span class="order-control-indicator">Проблем: {{ $order->managementSummary()['problem_count'] }}</span>
        @endif
    </div>
    @if (! $isTable && $order->deal_stage_changed_at)
        <div class="order-deal__changed">Последняя отметка менеджера {{ $order->deal_stage_changed_at->timezone('Europe/Minsk')->format('d.m.Y H:i') }}. Все изменения — в истории этапов и действий.</div>
    @endif
    @unless ($isAttention || $order->status === 'cancelled')
        @include('filament.resources.orders.review-status', ['order' => $order])
    @endunless
</section>
