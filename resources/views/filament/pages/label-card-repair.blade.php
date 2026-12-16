@if(auth()->user()?->isAdmin())
<details class="labels-box" @if($task && (data_get($task->payload,'label_card') || $task->type==='onec_label_card_repair')) open @endif>
<summary>Реквизиты одной карточки 1С · без заказа</summary>
<p>Сначала чтение. Затем подтвердите существующие роли изготовителя и импортёра, источники недостающих сведений и замену ошибочной ссылки. Цены, остатки, заказы и резервы не меняются.</p>
<form method="post" action="{{route('product-labels.read-card')}}" class="labels-grid">@csrf
@if($task && data_get($task->payload,'repair_task'))<input type="hidden" name="repair_task" value="{{$task->payload['repair_task']}}">@endif
@foreach(\App\Services\ProductLabels\LabelCardRepair::ENTITIES as $name=>$entity)
<label>{{$name}} · {{$entity}}<input name="keys[{{$name}}]" required value="{{$task && data_get($task->payload,'label_card') ? data_get($task->payload,'keys.'.$name) : ''}}" placeholder="GUID существующей записи 1С"></label>
@endforeach
<button>Прочитать карточку и источники из 1С</button></form>
@if($task && data_get($task->payload,'label_card') && $task->status==='done')
@php
$cardSource=null;$cardError=null;
try{$cardSource=app(\App\Services\ProductLabels\LabelCardRepair::class)->source($task);}catch(\DomainException $e){$cardError=$e->getMessage();}
@endphp
@if($cardError)<p class="labels-alert">{{$cardError}}</p>@endif
@if($cardSource)
<h3>{{$cardSource['item']['Description']}} · {{$cardSource['item']['Артикул']}}</h3>
<p>Получено {{$task->finished_at->timezone('Europe/Minsk')->format('d.m.Y H:i:s')}} Минск · версия {{$cardSource['item']['DataVersion']}}.</p>
<details><summary>Посмотреть точный ответ 1С и выбранные роли</summary><pre style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:30rem;overflow:auto">{{json_encode($cardSource,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)}}</pre></details>
@if(data_get($task->payload,'repair_task'))
<a href="{{route('product-labels.card-pdf',$task)}}" target="_blank" rel="noopener">Предпросмотр PDF 70 × 100 мм · 203 dpi · одна штука</a>
<p>PDF доступен две минуты после чтения. Печатайте в масштабе 100%. Физическую печать и сканирование проверяет менеджер.</p>
@else
<form method="post" action="{{route('product-labels.repair-card',$task)}}">@csrf
<input type="hidden" name="nonce" value="{{\Illuminate\Support\Str::uuid()}}">
<label>Подтверждённые значения и источник каждого (JSON: values и proofs)<textarea name="proposal" required rows="16" style="width:100%" placeholder='{"values":{"manufacturer":"...","manufacturer_address":"...","manufacturer_tax_id":"...","importer_address":"...","importer_tax_id":"...","importer_contacts":"...","purpose":"...","warranty":"...","barcode_type":"..."},"proofs":{}}'>{{old('proposal')}}</textarea></label>
<p>Изготовитель и ИНН — точные значения выбранного контрагента. Адреса — из его контактов 1С. Контакты, назначение, гарантия и тип кода требуют подтверждённого источника. Пропущенные строковые свойства будут добавлены в набор вида номенклатуры; другие карточки не заполняются.</p>
<label><input type="checkbox" name="reviewed" value="1" required> Проверил источники, точную номенклатуру и роли выбранных справочников. Подтверждаю замену изготовителя «{{$cardSource['item']['Производитель']['Description']??''}}» на «{{$cardSource['manufacturer']['Description']}}», импортёра «{{$cardSource['importer']['НаименованиеПолное']}}», страну «{{$cardSource['country']['Description']}}» и заполнение перечисленных реквизитов.</label>
<button>Записать подтверждённые реквизиты через мост</button><p>Нужен агент v22. Старый агент эту задачу не возьмёт. Повторное нажатие возвращает ту же задачу.</p></form>
@endif
@endif
@endif
@if($task && $task->type==='onec_label_card_repair')
<p>Задача №{{$task->id}}: {{$task->status}} · {{$task->error ?: $task->summary}}</p>
@if($task->status==='done')
@php($original=\App\Models\OneCAgentTask::find($task->payload['source_task']))
<form method="post" action="{{route('product-labels.read-card')}}">@csrf
@foreach($original->payload['keys'] as $name=>$key)<input type="hidden" name="keys[{{$name}}]" value="{{$key}}">@endforeach
<input type="hidden" name="repair_task" value="{{$task->id}}"><button>Перечитать 1С перед PDF 70 × 100</button></form>
@endif
@endif
</details>
@endif
