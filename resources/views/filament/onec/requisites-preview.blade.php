<div class="space-y-2 text-sm">
    <p><strong>Выбрано: {{ $records->count() }}. Максимум за раз: 100.</strong></p>
    <div style="max-height:300px;overflow:auto">
        <table style="width:100%;text-align:left"><thead><tr><th>Товар / артикул</th><th>Сейчас в 1С</th><th>Прочитано</th></tr></thead><tbody>
        @foreach($records as $record)
            <tr style="border-bottom:1px solid #8884"><td style="padding:8px">{{ data_get($record->native_requisites,'name',$record->description) }}<br><small>{{ $record->article }} · {{ $record->code }}</small></td>
                <td>{{ data_get($record->native_requisites,'fields.manufacturer.name') ?: (data_get($record->native_requisites,'fields.manufacturer.key') === \App\Services\Integrations\OneCBridge\OneCReferences::ZERO ? 'Не заполнен' : 'Не прочитан / ссылка не раскрыта') }}</td>
                <td>{{ $record->requisites_read_at?->timezone('Europe/Minsk')->format('d.m H:i') ?? 'Не прочитано' }}</td></tr>
        @endforeach
        </tbody></table>
    </div>
    <p>Замена проверяет исходный ID изготовителя и версию каждой карточки. Если карточка изменилась в 1С, запись остановится — нужно перечитать её.</p>
</div>