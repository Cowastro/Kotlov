<div class="space-y-3">
    @if (!$plans)
        <p>Выберите от 1 до 100 карточек.</p>
    @else
        <p>В 1С заполнятся только пустые поля. Для замены «РФ» сначала выберите «Только изготовитель в 1С». Другой импортёр остаётся без изменений.</p>
        <p>В CRM сохранятся название, исполнение, назначение и гарантия продавца 12 месяцев. Перед печатью реквизиты компаний и штрихкод проверяются по 1С.</p>
        <div style="max-height:42vh;overflow:auto">
            @foreach($records as $record)
                @php($plan = $plans[$record->ref_key])
                <div class="border-b py-3">
                    <strong>{{ $record->description }} · {{ $record->native_requisites['article'] ?? $record->code }}</strong>
                    @if(isset($plan['error']))
                        <p>Пропуск · {{ $plan['error'] }}</p>
                    @else
                        @php($profile = $plan['profile'])
                        <p>{{ $profile['compact']['title'] }} · {{ $profile['compact']['spec'] }}</p>
                        <p>{{ $profile['purpose'] }} · {{ $profile['warranty'] }}</p>
                        <p>{{ $profile['compact']['factory'] }} · ИНН {{ $profile['inn'] }} · {{ $profile['compact']['address'] }}</p>
                        @if(!str_starts_with($plan['warning'] ?? '', 'Другой импортёр'))
                            <p>{{ $profile['compact']['seller'] }} · УНП {{ $profile['unp'] }} · {{ $profile['compact']['office'] }}</p>
                        @endif
                        <p>1С · {{ collect($plan['changes'])->map(fn ($c) => \App\Services\ProductLabels\LabelMarking::FIELDS[$c['field']])->implode(', ') ?: 'без изменений' }}</p>
                        <p>{{ $plan['warning'] ? ((!empty($profile['await_exact_barcode']) ? 'Черновик без печати · ' : 'Без нового шаблона · ').$plan['warning']) : 'Сохранить шаблон · '.$profile['code'] }}</p>
                        <a href="{{ $profile['source'] }}" target="_blank" rel="noopener noreferrer" class="underline">Источник</a>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>
