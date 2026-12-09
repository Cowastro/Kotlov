@php
    $dealMail = app(\App\Services\CrmMail\DealCorrespondence::class)->read($getRecord()->id, auth()->user());
@endphp
@if ($dealMail['rows'] || $dealMail['unresolved'])
    <x-filament::section compact>
        <x-slot name="heading">Переписка по сделке — запросы отдельно</x-slot>
        <x-slot name="description">Черновик не означает отправку. Ответы и файлы относятся только к своему запросу.</x-slot>
        <div style="display: grid; gap: 1rem; min-width: 0; overflow-wrap: anywhere;">
            @foreach ($dealMail['rows'] as $branch)
                <x-filament::section compact wire:key="deal-mail-{{ $branch['draft_id'] ?? 'thread-'.$branch['id'] }}">
                    <x-slot name="heading">Запрос №{{ $branch['draft_id'] ?? $branch['id'] }} · {{ $branch['recipient'] ?: 'Получатель не выбран' }}</x-slot>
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
