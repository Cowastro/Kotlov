@php
    $assessment = \App\Models\CrmMailAssessment::where('thread_id', $getRecord()->id)->latest('message_id')->first();
    $meaning = $assessment?->payload;
@endphp
@if($meaning)
<x-filament::section compact>
    <x-slot name="heading">Разбор входящего письма</x-slot>
    <x-slot name="description">Письмо №{{ $assessment->message_id }} · {{ $meaning['summary'] }}</x-slot>
    <div class="crm-assistant-panel__content">
        @if($meaning['pilot_entry_id'] ?? null)<p><strong>Пилот — только внутренние черновики.</strong> Отправка и обновление прайсов запрещены. Пилот не запускает общую очередь.</p>@endif
        <p><strong>Что пришло:</strong> {{ $meaning['summary'] }}.</p>
        <p><strong>От кого:</strong> {{ $meaning['sender'] }}</p>
        @if($meaning['assortment'])<p><strong>Ассортимент:</strong> {{ $meaning['assortment'] }}</p>@endif
        @foreach($meaning['known_conditions'] as $label=>$condition)<p><strong>{{ $label }}:</strong> {{ $condition }}</p>@endforeach
        <p><strong>Дальше:</strong> {{ $meaning['next_step'] }}</p>
        <p><strong>Нужен ли ответ:</strong> {{ $meaning['reply_required'] ? 'Да — сначала проверить черновик или уточнение' : 'Нет' }}.</p>
        @if($meaning['question'])<p>{{ $meaning['question'] }}</p>@endif
        @foreach($meaning['issues'] as $issue)<p>{{ $issue }}</p>@endforeach
        <details class="crm-assistant-draft">
            <summary>На чём основан вывод</summary>
            <div class="crm-assistant-draft__content">
                @foreach($meaning['evidence'] as $source)<p>{{ $source['source'] }}: {{ $source['quote'] }}</p>@endforeach
                @foreach($meaning['attachment_evidence'] as $source)<p>{{ $source['file'] }}: {{ $source['quote'] }}</p>@endforeach
                <p>Учтены предыдущие письма: {{ implode(', ', $meaning['history_message_ids']) ?: 'нет' }}. Цитаты из предыдущих писем не считаются новой просьбой.</p>
            </div>
        </details>
        @if($price = $meaning['price_preview'])
            <p><strong>Прайс:</strong> {{ $price['source_date'] }} · {{ $price['rows'] }} строк · {{ count($price['changes']) }} изменений · {{ $price['missing_unchanged'] }} отсутствующих строк сохранены. BYN, НДС включён по заголовку файла. {{ isset($meaning['applied_batch_id']) ? 'Применён пакет №'.$meaning['applied_batch_id'] : 'Записей в цены и остатки: 0' }}.</p>
            @if($price['issues'])<details class="crm-assistant-draft"><summary>Требуют проверки: {{ count($price['issues']) }}</summary><div class="crm-assistant-draft__content crm-assistant-preview__body" tabindex="0">@foreach($price['issues'] as $issue)<p>{{ $issue }}</p>@endforeach</div></details>@endif
            <details class="crm-assistant-draft"><summary>Изменения до применения</summary><div class="crm-assistant-draft__content crm-assistant-preview__table"><table><thead><tr><th>Артикул</th><th>Закупка: было → будет</th><th>Свободно: было → будет</th></tr></thead><tbody>
            @foreach(array_slice($price['changes'],0,100) as $change)<tr><td>{{ $change['article'] }}</td><td>{{ $change['before']['price'] }} → {{ $change['after']['price'] }} BYN</td><td>{{ $change['before']['stock_quantity'] }} → {{ $change['after']['stock_quantity'] }} {{ $change['unit'] }}</td></tr>@endforeach
            </tbody></table><p>Показаны первые 100 изменений; полный расчёт сохранён с разбором. {{ isset($meaning['applied_batch_id']) ? 'Изменения записаны в журнал пакета; откат проверяет последующие правки.' : 'Пилот ничего не применяет.' }}</p></div></details>
        @endif
        @if($draft = $meaning['reply_draft'])
            <details class="crm-assistant-draft"><summary>Черновик для закупок — на проверке</summary><div class="crm-assistant-draft__content"><p>Кому: {{ $draft['recipient'] }}</p><p>Тема: {{ $draft['subject'] }}</p><div class="crm-assistant-preview__body">{{ $draft['body'] }}</div><p>{{ $draft['signature'] }}</p><p>Подготовлено внутри CRM. Не утверждено и не отправлено.</p></div></details>
        @endif
    </div>
</x-filament::section>
@endif
