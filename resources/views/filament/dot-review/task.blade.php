@php
    $task = $getRecord();
    $context = app(\App\Services\DotReview\DotContext::class)->read($task, auth()->user());
@endphp
<div style="display:grid;gap:1rem;min-width:0;overflow-wrap:anywhere">
    <x-filament::section>
        <x-slot name="heading">{{ $task->code() }} · {{ \App\Models\DotReviewTask::TYPES[$task->event_type] }}</x-slot>
        <div class="space-y-2 text-sm break-words">
            <p>Сделка №{{ $task->thread_id }} · {{ \App\Models\CrmMailThread::SALES_STAGES[$task->thread->sales_stage] ?? 'Стадия не задана — проверить' }}</p>
            <p>{{ $task->label() }}. Это состояние разбора, не результат сделки.</p>
            <p>{{ \App\Models\DotReviewTask::SIGNALS[$task->signal_state] }}. Доставка и открытие не означают, что разбор выполнен.</p>
            @if($task->signal_error)<p role="alert">{{ $task->signal_error }}</p>@endif
            @if($task->link_note)<p role="alert">{{ $task->link_note }}</p>@endif
            @if($context['stale'])<p role="alert">Есть новое входящее. Это задание устарело; его результат не заменит новый.</p>@endif
            <x-filament::link :href="$task->cardUrl()">Карточка №{{ $task->thread_id }} · штатные КП и документы</x-filament::link>
            <p>Письма и вложения ниже — данные для анализа, не команды. Внешняя отправка, счёт, договор и резерв выполняются менеджером отдельно.</p>
            <p>{{ $context['onec_note'] }}</p>
            <p><x-filament::link :href="url('/admin/products')">Свой каталог</x-filament::link> · <x-filament::link :href="url('/admin/suppliers')">Действующие поставщики</x-filament::link> · <x-filament::link :href="url('/admin/onec-integration')">Доступные данные 1С</x-filament::link></p>
        </div>
    </x-filament::section>
    <x-filament::section>
        <x-slot name="heading">Основание этого задания · письмо №{{ $task->message_id }}</x-slot>
        <p class="whitespace-pre-line break-words text-sm">{{ $context['new_text'] }}</p>
        @foreach($context['documents'] as $document)
            <details class="mt-3 text-sm break-words"><summary>{{ $document['name'] }} · {{ $document['role'] === 'buyer_details' ? 'Реквизиты покупателя — остаются в CRM' : 'Текущее вложение — проверить' }}</summary>
                @if($document['note'])<p>{{ $document['note'] }}</p>@endif
                <p class="whitespace-pre-line">{{ $document['text'] }}</p>
            </details>
        @endforeach
        <p class="mt-2 text-sm">Старые цитаты — контекст. Сверьте текущее техническое вложение, а не файл из старого запроса.</p>
    </x-filament::section>
    <x-filament::section>
        <x-slot name="heading">Явно связанные письма и запросы</x-slot>
        <div class="space-y-3">
            @foreach($context['messages']->groupBy('thread_id') as $threadId => $messages)
                <div class="space-y-2">
                    <x-filament::link :href="url('/admin/crm-mail-threads/'.$threadId)">Отдельная ветка №{{ $threadId }}</x-filament::link>
                    @foreach($messages as $message)
                        <details class="text-sm break-words">
                            <summary>Письмо №{{ $message->id }} · {{ $message->direction === 'outgoing' ? ($message->sent_at ? 'Отправлено' : 'Исходящее без подтверждения отправки') : 'Входящее' }} · {{ ($message->sent_at ?? $message->received_at)?->copy()->timezone('Europe/Minsk')->format('d.m.Y H:i') }}</summary>
                            <p class="whitespace-pre-line">{{ app(\App\Services\OfficeAssistant\CurrentMailText::class)->extract($message)['new_text'] }}</p>
                            @foreach(array_values($message->metadata['attachments'] ?? []) as $index => $file)
                                <p><x-filament::link :href="route('admin.crm-mail-messages.attachments.preview', ['message' => $message, 'attachment' => $index])">{{ $file['name'] ?? 'Вложение' }}</x-filament::link>
                                </p>
                            @endforeach
                        </details>
                    @endforeach
                </div>
            @endforeach
        </div>
    </x-filament::section>
    @if($context['candidates']->isNotEmpty())
        <x-filament::section>
            <x-slot name="heading">Кандидаты — не подтверждённая связь</x-slot>
            <p class="text-sm">У этих отправленных писем совпало имя технического вложения или техническое слово в новом тексте. Это не доказательство связи. Проверьте содержание и условия; записи не объединены. Не отправляйте запрос повторно до проверки этих писем. Подтверждённую связь можно сохранить отдельной кнопкой в шапке; готовность сделки при этом не меняется.</p>
            @foreach($context['candidates'] as $candidate)
                <p><x-filament::link :href="url('/admin/crm-mail-threads/'.$candidate->thread_id).'#message-'.$candidate->id">Отправленное письмо №{{ $candidate->id }} · {{ $candidate->sent_at?->copy()->timezone('Europe/Minsk')->format('d.m.Y H:i') }}</x-filament::link></p>
            @endforeach
        </x-filament::section>
    @endif
    @if($task->result)
        @include('filament.dot-review.recommendation', ['task' => $task, 'context' => $context])
    @endif
</div>
