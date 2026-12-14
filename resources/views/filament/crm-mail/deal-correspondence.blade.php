@php
    $dealMail = app(\App\Services\CrmMail\DealCorrespondence::class)->read($getRecord()->id, auth()->user());
@endphp
@if ($dealMail['rows'] || $dealMail['unresolved'])
    <x-filament::section compact>
        <x-slot name="heading">Переписка по сделке — запросы отдельно</x-slot>
        <x-slot name="description">Черновик не означает отправку. Ответы и файлы относятся только к своему запросу.</x-slot>
        <div style="display: grid; gap: 1rem; min-width: 0; overflow-wrap: anywhere;">
            @foreach ($dealMail['rows'] as $branch)
                <x-filament::section compact wire:key="deal-mail-{{ $branch['request_message_id'] ?? $branch['draft_id'] ?? 'thread-'.$branch['id'] }}">
                    <x-slot name="heading">Запрос №{{ $branch['request_message_id'] ?? $branch['draft_id'] ?? $branch['id'] }} · {{ $branch['recipient'] ?: 'Получатель не выбран' }}</x-slot>
                    <div style="display: grid; gap: 0.5rem; min-width: 0;">
                        <p><strong>{{ $branch['state'] }}</strong>{{ $branch['selected'] ? ' · Выбран для поставки' : '' }}</p>
                        @if ($branch['sent_at'])<p>Фактическая отправка: {{ $branch['sent_at'] }}</p>@endif
                        <p>Следующий шаг: {{ $branch['next_step'] }}</p>
                        @if ($branch['id'])
                            <x-filament::link :href="url('/admin/crm-mail-threads/'.$branch['id'])">Открыть независимый запрос</x-filament::link>
                        @endif
                        @if ($branch['confirmations'])
                            @foreach ($branch['confirmations'] as $productId => $confirmation)
                                <p>{{ $confirmation['sku'] ?? 'Позиция '.$productId }} · Подтверждено: {{ $confirmation['quantity'] }} шт. @if (isset($confirmation['money_schema']))
                                    · Исходная цена за единицу: {{ $confirmation['original_amount'] }} {{ $confirmation['original_currency'] ?: '— валюта не указана' }}
                                    @endif
                                    @if (app(\App\Services\OfficeAssistant\SupplierQuoteMoney::class)->confirmed($confirmation))
                                    · Итоговая цена за единицу: {{ $confirmation['cost_byn_gross'] }} BYN
                                    @else
                                    · Цена и пересчёт требуют проверки, итог не рассчитан
                                    @endif · Срок: {{ $confirmation['date'] }} · Основание: входящее №{{ $confirmation['message_id'] }}.</p>
                            @endforeach
                        @else
                            <p>Количество, цена и срок ещё не подтверждены для выбранного комплекта.</p>
                        @endif
                        <details>
                            <summary>Текст внутреннего черновика</summary>
                            <p style="white-space: pre-wrap;">{{ $branch['subject'] }}<br>{{ $branch['body'] }}</p>
                        </details>
                        @foreach ($branch['messages'] as $branchMessage)
                            <details wire:key="deal-message-{{ $branchMessage->id }}">
                                <summary>
                                    {{ match ($branchMessage->direction) { 'incoming' => 'Входящее', 'outgoing' => 'Исходящее', default => 'Почтовый черновик — не отправлен' } }}
                                    №{{ $branchMessage->id }} · {{ $branchMessage->sent_at ?? $branchMessage->received_at ?? $branchMessage->created_at }} · {{ $branchMessage->from_email }}
                                </summary>
                                <p style="white-space: pre-wrap;">{{ $branchMessage->text_body ?: strip_tags((string) $branchMessage->html_body) }}</p>
                                @foreach (($branchMessage->metadata['attachments'] ?? []) as $index => $file)
                                    <p><x-filament::link :href="route('admin.crm-mail-messages.attachments.download', ['message' => $branchMessage->id, 'attachment' => $index])">{{ $file['name'] ?? 'Вложение' }}</x-filament::link></p>
                                @endforeach
                            </details>
                        @endforeach
                    </div>
                </x-filament::section>
            @endforeach
            @if ($dealMail['unresolved'])
                <x-filament::section compact>
                    <x-slot name="heading">Связь требует ручной сверки — не подтверждение наличия</x-slot>
                    @foreach ($dealMail['unresolved'] as $item)
                        <p>{{ $item['reason'] }}</p>
                        <x-filament::link :href="url('/admin/crm-mail-threads/'.$item['message']->thread_id)">Проверить отдельную карточку · письмо №{{ $item['message']->id }}</x-filament::link>
                    @endforeach
                </x-filament::section>
            @endif
        </div>
    </x-filament::section>
@endif

@if ($dealMail['quote_review'] ?? null)
    <x-filament::section compact>
        <x-slot name="heading">Сверка для КП — внутренняя информация</x-slot>
        <div style="display:grid;gap:.75rem;min-width:0;overflow-wrap:anywhere">
            @foreach ($dealMail['quote_review']['issues'] as $issue)
                <p class="text-warning-600">{{ $issue }}</p>
            @endforeach
            @foreach ($dealMail['quote_review']['rows'] as $line)
                <div>
                    <strong>{{ $line['sku'] }} · {{ $line['name'] }} · нужно {{ $line['quantity'] }} {{ $line['unit'] }}</strong>
                    <p>Подтверждённая закупка: {{ $line['purchase_quantity'] }} {{ $line['unit'] }} · {{ $line['purchase_cost_byn'] === null ? 'цена не подтверждена' : number_format($line['purchase_cost_byn'], 2, '.', ' ').' BYN за единицу' }} · срок: {{ implode(', ', $line['dates']) ?: 'не подтверждён' }}.</p>
                    <p>Требования: {{ implode(', ', $line['required']) ?: 'точная модель/артикул' }}. Подтверждено: {{ implode(', ', $line['confirmed']) ?: 'нет отдельных подтверждений характеристик' }}.</p>
                    @foreach ($line['evidence'] as $evidence)
                        <p class="text-xs">Основание: входящее №{{ $evidence['message_id'] }}, {{ $evidence['source'] }}.</p>
                    @endforeach
                </div>
            @endforeach
            <p>Розничные цены утверждаются отдельно. Подготовка КП не означает готовность к отправке.</p>
            @if ($dealMail['quote_review']['document_id'])
                <x-filament::link :href="\App\Filament\Resources\CommercialDocuments\CommercialDocumentResource::getUrl('view', ['record' => $dealMail['quote_review']['document_id']], panel: 'admin')">Открыть существующий черновик КП</x-filament::link>
            @endif
        </div>
    </x-filament::section>
@endif
