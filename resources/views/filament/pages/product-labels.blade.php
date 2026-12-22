<x-filament-panels::page>
<style>.labels-box{padding:18px;border:1px solid #9995;border-radius:12px;margin-bottom:16px}.labels-box input,.labels-box select{color:#111;background:#fff;padding:8px;border:1px solid #aaa;border-radius:6px;max-width:100%}.labels-box button,.labels-link{display:inline-block;background:#f4f4f5;color:#27272a;padding:9px 14px;border:0;border-radius:8px;cursor:pointer;margin:4px}.labels-grid{display:flex;flex-wrap:wrap;gap:12px;align-items:end}.labels-alert{padding:12px;border-left:3px solid #df4145;margin:8px 0}.label-line{padding:14px 0;border-bottom:1px solid #9994}.label-id{font-size:11px;overflow-wrap:anywhere;opacity:.7}.labels-box label{display:block}.labels-search label>select{display:block;margin-top:5px}.label-preview{background:white;color:black;border:1px dashed #aaa;position:relative;flex-shrink:0;box-sizing:border-box}.label-preview .txt{position:absolute;top:1.5mm;left:1.5mm;white-space:nowrap;line-height:1.14}.label-preview .digits{position:absolute;bottom:1mm;width:100%;text-align:center;font-size:7pt}.labels-scroll{overflow:auto}.labels-intro{display:flex;gap:14px;align-items:flex-start;margin-bottom:12px}.labels-intro h2,.labels-box h2{font-size:18px;font-weight:650;margin-bottom:6px}.labels-intro p,.labels-muted{color:#71717a;font-size:14px}.labels-icon{display:grid;place-items:center;width:42px;height:42px;border-radius:12px;background:#df414512;color:#df4145;font-size:25px}.labels-steps{font-size:12px;color:#71717a;margin-top:8px}.labels-steps span{margin:0 10px}.labels-box .labels-primary{background:#df4145;color:white}.labels-number{flex:1;min-width:190px;max-width:440px}.labels-number input{display:block;width:100%;margin-top:5px}.labels-filters{flex-basis:100%}.labels-box summary{cursor:pointer;font-size:14px}.labels-filters .labels-grid{margin-top:12px}.labels-result{display:flex;justify-content:space-between;align-items:center;gap:12px;border-top:1px solid #9993;padding:14px 0}.labels-result p{font-size:13px;color:#71717a;margin-top:3px}.labels-results{margin-top:14px}.labels-diagnostics>.labels-box{margin-top:14px}.dark .labels-box button,.dark .labels-link{background:#3f3f46;color:#fafafa}.dark .labels-box .labels-primary{background:#df4145}.labels-box input[type=checkbox]{width:auto}@media(max-width:600px){.labels-result{align-items:flex-start;flex-direction:column}.labels-number{max-width:none}.labels-search .labels-grid>button{margin:0;min-height:40px}.labels-steps span{margin:0 4px}}</style>
<style>
.labels-search .labels-grid{align-items:flex-end;gap:14px}
.labels-search select,.labels-search input,.labels-search .labels-primary{height:44px;margin:0}
.labels-search .labels-number{max-width:none}
.labels-search .labels-primary{min-width:130px;font-weight:600}
.labels-recent{display:flex;align-items:center;justify-content:space-between;padding:12px 0;gap:8px;border-top:1px solid #9993;flex-wrap:wrap}
.labels-recent:hover strong,.labels-box summary:hover{color:#df4145}
.labels-recent small,.labels-box .label-meta{opacity:.75;font-size:13px}
.labels-box .pick-line{display:flex;align-items:center;gap:12px;cursor:pointer}
.pick-line input{accent-color:#df4145;min-height:18px;min-width:18px}
.pick-line span:nth-child(2){flex:1}
.pick-line small{display:block;opacity:.8;margin-top:3px}
.label-line summary{padding:6px 0}
.label-ok{color:#15803d}.dark .label-ok{color:#86efac}
.labels-confirm{display:flex;gap:12px;flex-wrap:wrap;align-items:center;justify-content:space-between;padding-top:16px}
.dark .labels-muted,.dark .labels-result p{color:#a1a1aa}
@media(max-width:600px){.labels-search .labels-grid>label,.labels-search select,.labels-search button,.labels-confirm button{width:100%}.pick-line{flex-wrap:wrap}.pick-line span:nth-child(2){min-width:65%}}
</style>
@if($order)<div class="labels-box">Заказ CRM: <a href="{{ \App\Filament\Resources\Orders\OrderResource::getUrl('view',['record'=>$order->id]) }}">{{ $order->number }}</a> · 1С {{ $order->onec_order_number ?: ($order->onec_order_guid ?: 'не связан') }}.</div>
@endif
@if($errors->any())<div class="labels-alert" role="alert">
@foreach($errors->all() as $message)<p>{{ $message }}</p>
@endforeach</div>
@endif
@if($error)<div class="labels-alert">{{ $error }}</div>
@endif
<div class="labels-box labels-search">
<form method="post" action="{{route('product-labels.lookup')}}" class="labels-grid">@csrf
<label>Документ<select name="document_type"><option value="shipment" @selected($documentType==='shipment')>Из реализации</option><option value="order" @selected($documentType==='order')>Из заказа</option></select></label>
@if($order)<input type="hidden" name="order" value="{{$order->id}}">@endif
<label class="labels-number">Номер документа<input name="number" value="{{$number}}" maxlength="40" placeholder="Например, 2186" required autocomplete="off"></label>
<button class="labels-primary">Найти</button>
<details class="labels-filters"><summary>Дата и организация</summary><div class="labels-grid">
<label>С даты<input type="date" name="from" value="{{request('from')}}"></label><label>По дату<input type="date" name="to" value="{{request('to')}}"></label>
<label>Организация<select name="organization"><option value="">Все доступные</option>@foreach($organizations as $o)<option value="{{$o->ref_key}}" @selected(request('organization')===$o->ref_key)>{{$o->description}}</option>@endforeach</select></label>
</div></details></form>
</div>
@if(!$preview && !$task && $documents->isNotEmpty())
<section class="labels-box"><h2>Недавние документы</h2>
@foreach($documents->take(5) as $recent)
<a class="labels-recent" href="{{ \App\Filament\Pages\ProductLabels::getUrl(['document'=>$recent->id,'order'=>$order?->id]) }}">
<span><strong>{{ $recent->snapshot['number'] }}</strong> · {{ \Carbon\Carbon::parse($recent->snapshot['date'])->format('d.m.Y') }}<br><small>{{ $recent->snapshot['organization'] ?? '1С' }} · Позиций {{ count($recent->snapshot['lines']) }} · Этикеток {{ array_sum(array_column($recent->snapshot['lines'],'quantity')) }}</small></span><span>Открыть →</span></a>
@endforeach
</section>
@endif
@if($task && ($task->payload['refresh_task_id'] ?? null) && $doc)
@php($task = \App\Models\OneCAgentTask::where('created_by',auth()->id())->find($task->payload['refresh_task_id']) ?? $task)
@endif
@if(($task && in_array($task->status,\App\Models\OneCAgentTask::ACTIVE,true)) || ($batch && $batch->verification_status==='waiting'))
<div x-data="{ edited: false }" x-on:input.window="edited=true" x-init="let key='labels-wait-'+location.href; let start=Number(sessionStorage.getItem(key)) || Date.now(); sessionStorage.setItem(key,start); if(Date.now()-start < 45000) setTimeout(() => { if (!document.hidden && !edited && document.activeElement === document.body) window.location.reload() }, 3500)"  class="labels-muted">Ждём ответ 1С…</div>
@endif
@if($task && !($preview && ($task->payload['label_sync'] ?? null) && $task->status === 'done'))<div class="labels-box"><h2>{{data_get($task->payload,'label_entity')==='Document_РеализацияТоваровУслуг' ? 'Реализация' : 'Документ 1С'}} · {{$task->statusLabel()}}</h2><a class="labels-link" href="{{url()->full()}}">Обновить статус</a>@if($task->error)<p class="labels-alert">{{$task->error}}</p>@endif
@if(data_get($task->payload,'refresh_task_id'))
<a class="labels-link" href="{{\App\Filament\Pages\ProductLabels::getUrl(['document'=>$doc?->id,'task'=>$task->payload['refresh_task_id']])}}">Проверить обратное чтение после записи</a>
@endif
@if(data_get($task->payload,'parts.label_orders.code')===200)<details><summary>Данные обмена</summary><a class="labels-link" href="{{route('product-labels.raw',$task)}}">Исходный ответ 1С</a></details>
@endif
@if(data_get($task->payload,'parts.label_orders.code')===200)
@if(data_get($task->payload,'label_document_key'))
@if($labelTemplates && !data_get($task->payload,'label_template_key'))<form method="post" action="{{route('product-labels.template',$task)}}">@csrf @if($order)<input type="hidden" name="order" value="{{$order->id}}">@endif <label>Тип кода из штатного шаблона 1С<select name="template_key" required><option value="">Выберите шаблон явно</option>@foreach($labelTemplates as $template)<option value="{{$template['Ref_Key']}}">{{$template['Description']}} · {{$template['ТипШтрихкода']}}</option>@endforeach</select></label><p>Это выбор кодировки для этого предпросмотра, без изменения шаблона или карточек 1С. Состав и выбранный шаблон будут перечитаны.</p><button>Применить шаблон</button></form>@endif
<form method="post" action="{{route('product-labels.consume',$task)}}">@csrf @if($order)<input type="hidden" name="order" value="{{$order->id}}">@endif <button>Открыть позиции</button></form>
@else
@if($readOrders && $labelMetadata)
@foreach($readOrders as $readOrder)<div class="labels-result"><div><strong>{{$readOrder['Number']}}</strong><p>{{\Carbon\Carbon::parse($readOrder['Date'])->format('d.m.Y')}} · {{$organizations->firstWhere('ref_key',$readOrder['Организация_Key']??'')?->description ?: '1С'}} · {{count($readOrder['Товары']??[])}} строк</p></div><form method="post" action="{{route('product-labels.details',$task)}}">@csrf @if($order)<input type="hidden" name="order" value="{{$order->id}}">@endif <input type="hidden" name="document_key" value="{{$readOrder['Ref_Key']}}"><input type="hidden" name="metadata" value="{{$labelMetadata->id}}"><button class="labels-primary">Проверить позиции и штрихкоды</button></form></div>@endforeach
@elseif(!$readOrders)<p>Ответ 1С не содержит подходящего документа.</p>
@endif
<details><summary>Технические параметры чтения</summary><form method="post" action="{{route('product-labels.details',$task)}}">@csrf @if($order)<input type="hidden" name="order" value="{{$order->id}}">@endif <label>ID документа из ответа 1С<input name="document_key" required></label><label>Номер успешного чтения метаданных<input name="metadata" type="number" required></label><button>Прочитать все данные строк и точные штрихкоды</button></form><p>Поля и реестр выбираются только из полученных метаданных этой 1С. Если их нет в REST, будет показан недостающий контракт. Унаследованные коды не используются.</p></details>
@endif
@endif
</div>
@endif
@if($batch)
<div class="labels-box"><h2>Комплект №{{$batch->id}} · {{ ['required'=>'Нужна проверка','waiting'=>'Ожидает чтения 1С','verified'=>(app(\App\Services\ProductLabels\LabelSync::class)->printable($batch) ? 'Подтверждён чтением 1С' : 'Проверка устарела — перечитайте 1С'),'changed'=>'Данные изменились','failed'=>'Проверка не пройдена'][$batch->verification_status] ?? $batch->verification_status }}</h2><p>PDF выдаётся только после повторного успешного чтения 1С. Получение задачи не означает готовность.</p>
@if(app(\App\Services\ProductLabels\LabelSync::class)->printable($batch))
<a class="labels-link" href="{{route('product-labels.pdf',$batch)}}" target="_blank">Открыть проверенный PDF</a><p>Проверено {{$batch->verified_at->timezone('Europe/Minsk')->format('d.m.Y H:i:s')}} Минск. Доступно 30 секунд.</p>
@endif
@if($batch->verification_diff)
<details open><summary>Что изменилось / причина отказа</summary><pre style="white-space:pre-wrap;overflow-wrap:anywhere">{{json_encode($batch->verification_diff,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)}}</pre></details>
@endif
<form method="post" action="{{route('product-labels.reverify',$batch)}}">@csrf<button>Перечитать 1С перед печатью</button></form><a class="labels-link" href="{{url()->full()}}">Обновить статус</a></div>
@endif
@if($preview)
@php($companyOptions = $doc->source_task_id ? app(\App\Services\ProductLabels\LabelLibrary::class)->templates($preview['document']['organization_key']) : [])
<div class="labels-box"><form method="post" action="{{route('product-labels.refresh',$doc)}}">@csrf @if($order)<input type="hidden" name="order" value="{{$order->id}}">@endif<input type="hidden" name="format" value="{{$preview['format']}}"><input type="hidden" name="dpi" value="{{$preview['dpi']}}"> <button>Обновить из 1С</button></form><h2>Предпросмотр · {{$preview['document']['number']}}</h2><p class="label-meta">Обновлено {{\Carbon\Carbon::parse($preview['document']['exported_at'])->timezone('Europe/Minsk')->format('d.m.Y H:i')}} Минск</p><form method="get" class="labels-grid"><input type="hidden" name="document" value="{{$doc->id}}">
@if($order)<input type="hidden" name="order" value="{{$order->id}}">
@endif<label>Формат<select name="format"><option value="40x42" @selected($preview['format']==='40x42')>40 × 42 мм</option><option value="70x100" @selected($preview['format']==='70x100')>70 × 100 мм · расширенный</option></select></label><label>Принтер<select name="dpi">
@foreach([203,300,600] as $dpi)<option @selected($dpi===$preview['dpi'])>{{$dpi}}</option>
@endforeach</select></label><button>Обновить предпросмотр</button></form>
@foreach($preview['errors'] as $message)<div class="labels-alert">{{$message}}</div>
@endforeach
<form method="post" id="labels-issue" action="{{route('product-labels.issue',$doc)}}">@csrf<input type="hidden" name="fingerprint" value="{{$preview['fingerprint']}}"><input type="hidden" name="format" value="{{$preview['format']}}"><input type="hidden" name="dpi" value="{{$preview['dpi']}}"><input type="hidden" name="nonce" value="{{(string)\Illuminate\Support\Str::uuid()}}">
@if($order)<input type="hidden" name="order" value="{{$order->id}}">
@endif
</form>
@foreach($preview['rows'] as $l)
<div class="label-line">
<label class="pick-line"><input type="checkbox" form="labels-issue" name="selected[]" value="{{$l['line_key']}}" checked>
<span><strong>{{$l['name']}}</strong> {{$l['variant']}}<small>{{ $l['article'] }} · {{ $l['barcode']['code'] ?? 'Нет штрихкода' }}</small></span>
<span><strong>× {{ $l['quantity'] }}</strong>
@if(!$l['errors'] && !$preview['errors'])<small class="label-ok">Готово</small>@endif</span></label>
<details><summary>Изготовитель, импортёр и сведения этикетки</summary><p class="label-id">Строка {{$l['line_key']}} · Номенклатура {{$l['item_key']}} · Характеристика {{$l['characteristic_key']}} · Упаковка {{$l['package_key']}}</p>
@foreach(\App\Services\ProductLabels\LabelMarking::FIELDS as $key=>$caption)<p><strong>{{$caption}}:</strong> {{$l['marking_resolved']['fields'][$key] ?: 'не заполнено'}} <small>{{$l['marking_resolved']['sources'][$key]}}</small></p>
@endforeach</details>
@if($l['errors'])
@include('filament.pages.label-complete-line')
<details class="labels-alert"><summary>Что мешает печати: {{count($l['errors'])}}</summary><ul>@foreach($l['errors'] as $e)<li>{{$e}}</li>@endforeach</ul></details>
@if(empty($l['barcode']['code']) && $doc->source_task_id && auth()->user()->isAdmin())
<details><summary>Зарегистрировать штрихкод штуки в 1С</summary>
<form method="post" action="{{route('product-labels.register-barcode',$doc)}}">@csrf
<input type="hidden" name="key" value="{{$l['item_key']}}">
<input type="hidden" name="fingerprint" value="{{$doc->fingerprint}}">
<label>EAN-13 с этикетки {{$l['article']}} <input name="ean" required inputmode="numeric" pattern="[0-9]{13}" maxlength="13"></label>
<label><input name="reviewed" type="checkbox" required> Проверил артикул и код одной штуки. Подтверждаю запись в 1С.</label>
<button>Записать и сверить в 1С</button>
</form></details>
@endif
@endif
@endif
<details><summary>Посмотреть этикетку</summary>@if(isset($l['layout'],$l['text']))
@if($l['errors'])<p><strong>Предпросмотр неполный — печать заблокирована.</strong></p>@endif
@php($b=$l['layout'])
@php($w=$preview['format']==='40x42'?40:70)
@php($h=$preview['format']==='40x42'?42:100)
<div class="labels-scroll"><div class="label-preview" style="width:{{$w}}mm;height:{{$h}}mm">
@if(isset($b['styles']))
@include('pdf.compact-label')
@else
@foreach($l['text'] as $j=>$t)<div style="position:absolute;left:1.5mm;top:{{1.5+$j*($w===40?5.5:8)*1.25*25.4/72}}mm;font-size:{{$w===40?5.5:8}}pt;line-height:1;white-space:nowrap;font-weight:{{$j===0?'bold':'normal'}}">{{$t}}</div>
@endforeach
@foreach(str_split($b['bits']) as $i=>$bit)
@if($bit==='1')<i style="position:absolute;left:{{($w-$b['width'])/2+($b['left']+$i)*$b['x']}}mm;top:{{$h-3.5-5*$b['x']-$b['height']}}mm;width:{{$b['x']}}mm;height:{{$b['height']}}mm;background:black"></i>
@endif
@endforeach<div class="digits">{{$b['code']}}</div>
@endif
</div></div>@if(isset($b['styles']))<p>Внутренняя наклейка. Укороченный код 9,6 мм вне стандарта GS1. Проверьте сканером одну этикетку перед тиражом.</p>@endif<details><summary>Параметры штрихкода</summary><p>{{$b['type']}} · модуль {{$b['dots']}} точек · ширина с полями {{round($b['width'],2)}} мм. Источник: {{$l['barcode']['evidence']}}</p></details>
@elseif(isset($l['preview_text']))
@php($w=$preview['format']==='40x42'?40:70)
@php($h=$preview['format']==='40x42'?42:100)
<p><strong>Неполный предпросмотр. Размещение штрихкода не подтверждено, печать заблокирована.</strong></p>
<div class="labels-scroll"><div class="label-preview" style="width:{{$w}}mm;height:{{$h}}mm">
@foreach($l['preview_text'] as $j=>$t)<div style="position:absolute;left:1.5mm;top:{{1.5+$j*($w===40?5.5:8)*1.25*25.4/72}}mm;font-size:{{$w===40?5.5:8}}pt;line-height:1;white-space:nowrap;font-weight:{{$j===0?'bold':'normal'}}">{{$t}}</div>@endforeach
<div style="position:absolute;bottom:4mm;left:1.5mm;right:1.5mm;height:{{$w===40?8:23}}mm;border:1px dashed #aaa;display:grid;place-items:center;font-size:{{$w===40?5:8}}pt">Штрихкод не размещён — см. причину выше</div><div class="digits">{{$l['barcode']['code'] ?? ''}}</div>
</div></div>
@endif</details></div>
@endforeach
@if(collect($preview['rows'])->contains(fn($r)=>isset($r['layout']['styles'])))
<p class="label-meta">40 × 42 мм · Внутренняя наклейка с коротким кодом вне стандарта GS1. Проверьте одну наклейку сканером.</p>
@endif
<div class="labels-confirm"><label><input form="labels-issue" type="checkbox" name="reviewed" value="1" required> Проверил позиции, количество и этикетки</label><button form="labels-issue" class="labels-primary" @disabled(count($preview['errors'])>0 || collect($preview['rows'])->every(fn($row)=>!empty($row['errors'])))>Подготовить PDF</button></div>
<p class="label-meta">Снимите отметки с ненужных позиций. Перед печатью CRM сверит данные с 1С. Масштаб печати 100%.</p>
@if($batches->isNotEmpty())<label>Комплект <select form="labels-issue" name="reprint_of"><option value="">Первичная печать</option>
@foreach($batches as $batch)<option value="{{$batch->id}}">Повтор комплекта №{{$batch->id}} · {{$batch->created_at->timezone('Europe/Minsk')->format('d.m H:i')}}</option>
@endforeach</select></label>
@endif</div>
@endif
@if($preview && $doc->source_task_id)
<details class="labels-box"><summary>Дополнительно · ручная настройка полей 1С</summary><p>Только пустые реквизиты. Подготовленные значения не участвуют в этикетке до записи и обратного чтения. Для ссылочного поля нужен GUID существующего справочника, не выдуманное название.</p>
@foreach(collect($preview['rows'])->unique('item_key') as $line)
<details><summary>{{$line['article']}} · {{$line['item_key']}}</summary><form method="post" action="{{route('product-labels.update',$doc)}}">@csrf<input type="hidden" name="nonce" value="{{(string)\Illuminate\Support\Str::uuid()}}"><input type="hidden" name="item_key" value="{{$line['item_key']}}"><input type="hidden" name="fingerprint" value="{{$doc->fingerprint}}">
@foreach(app(\App\Services\ProductLabels\LabelOneCFields::class)->mapping() as $key=>$spec)
@if(empty($line['marking_resolved']['fields'][$key]))
<label>{{\App\Services\ProductLabels\LabelMarking::FIELDS[$key]}}
@if(($spec['kind']??'additional')==='native') · GUID справочника
@endif<input name="values[{{$key}}]" maxlength="500"></label><label>Подтверждающий документ<input name="proofs[{{$key}}]" maxlength="250"></label>
@endif
@endforeach
<label><input type="checkbox" name="reviewed" value="1" required> Подтвердил значения и источники. Записать только недостающие данные в эту карточку 1С</label><button>Сохранить недостающее в 1С и перечитать</button></form></details>
@endforeach
</details>
@endif
<details class="labels-box labels-diagnostics"><summary>Диагностика и настройки обмена</summary>
<div class="labels-box"><strong>Данные этикетки — из номенклатуры 1С</strong><p>Изготовитель, страна, импортёр и прочие реквизиты не вводятся отдельной базой в KOTLOV. Если сведений нет, укажите подтверждённые значения и источник ниже: мост заполнит только пустые поля существующей карточки 1С и перечитает её. Если поле ещё не заведено в 1С, сначала настройте реквизит там. После обратного чтения обновите предпросмотр. Автоматической подстановки по названию нет.</p><details><summary>Соответствие полей номенклатуры 1С (только GUID, без отдельной базы реквизитов)</summary><p>Значения берутся из карточки 1С. Для дополнительных строковых реквизитов указываются точные GUID существующих свойств и колонка. Производитель, страна и явно подтверждённая роль импортёра могут ссылаться на существующий справочник. Схема 1С не меняется.</p>
@if(auth()->user()->isAdmin())
<form method="post" action="{{route('product-labels.field-map')}}">@csrf<label>Карта полей JSON<textarea name="mapping" rows="8" style="width:100%;color:#111">{{json_encode(app(\App\Services\ProductLabels\LabelOneCFields::class)->mapping(),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)}}</textarea></label><label><input type="checkbox" name="reviewed" value="1" required> Проверил GUID, типы реквизитов и роли ссылок в 1С</label><button>Сохранить карту полей 1С</button></form>
@else
<p>Карту полей настраивает администратор по фактической схеме 1С.</p>
@endif
</details></div>
<details><summary>Прочитать актуальный заказ через мост (без обновления статусов)</summary><form method="post" action="{{route('product-labels.read')}}" class="labels-grid">@csrf<label>Документ<select name="document_type"><option value="shipment">Из реализации</option><option value="order" selected>Из заказа</option></select></label><label>Точный номер<input name="number" required value="{{request('number',$order?->onec_order_number)}}"></label><label>С<input type="date" name="from" required value="{{now()->format('Y-m-d')}}"></label><label>По<input type="date" name="to" required value="{{now()->format('Y-m-d')}}"></label><label>Организация<select name="organization" required>
@foreach($organizations as $o)<option value="{{$o->ref_key}}">{{$o->description}}</option>
@endforeach</select></label><button>Запросить чтение</button></form><p>Только чтение выбранного документа 1С. Запрос не создаёт заказ CRM. Доступность чтения подтверждается ответом моста, не этой кнопкой.</p>
<form method="post" action="{{route('product-labels.metadata')}}">@csrf<button>Проверить поля обмена 1С</button></form></details>@include('filament.pages.label-card-repair')
<details class="labels-box"><summary>Проверить штрихкоды товара напрямую в 1С</summary>
<p>Читается основной регистр по точному GUID номенклатуры. XLS, поле GTIN и штрихкод базового товара не подставляются. Заказ и комплект этикеток не создаются.</p>
<form method="post" action="{{route('product-labels.metadata')}}">@csrf<button>Сначала прочитать метаданные 1С</button></form>
<form method="post" action="{{route('product-labels.read-barcodes')}}" class="labels-grid">@csrf
<label>GUID номенклатуры 1С<input name="item_key" required></label>
<label>Номер успешного чтения метаданных<input name="metadata" type="number" min="1" required></label>
<button>Прочитать штрихкоды из регистра 1С</button></form>
<p>Если реестр не опубликован или недоступен, показана причина. Публикация и права 1С автоматически не меняются.</p></details>
@if($barcodeError)<div class="labels-alert">Чтение штрихкодов не подтверждено: {{$barcodeError}}</div>
@endif
@if($barcodeResult)<div class="labels-box"><h2>Штрихкоды из базы 1С</h2>
<p>{{$barcodeResult['item']['Description']}} · {{$barcodeResult['item']['Артикул'] ?? ''}}</p>
<p>Источник: {{$barcodeResult['source']}} · задача №{{$task->id}} · {{$barcodeResult['read_at']?->timezone('Europe/Minsk')->format('d.m.Y H:i:s')}} Минск.</p>
@if(!$barcodeResult['rows'])<p>Этот ответ 1С не вернул ни одного штрихкода выбранной номенклатуры.</p>
@endif
@if($barcodeResult['ambiguous'])<p class="labels-alert">У одной связки несколько штрихкодов: код для печати автоматически не выбран.</p>
@endif
@foreach($barcodeResult['rows'] as $r)<div class="label-line"><strong>{{$r['Штрихкод']}}</strong>
<p>Товар: {{$r['Номенклатура_Key']}}<br>Характеристика: {{$r['Характеристика_Key']}}<br>ID упаковки/единицы: {{$r['Упаковка_Key']}} ({{$r['source_unit_field']}})</p>
<p>Тип из 1С: {{$r['ТипШтрихкода'] ?: 'не передан — тип не угадывается, печать по этому ответу недоступна'}}.</p></div>
@endforeach
<p>Это проверка чтения регистра. Для рабочей печати нужны полный состав заказа, реквизиты и повторное чтение перед PDF.</p></div>
@endif
</details>
<details class="labels-box"><summary>Загрузить выгрузку из 1С</summary><p>Если нужные поля ещё не опубликованы в OData: JSON по контракту v1 (пример приложен к PR). Поля строки: ID номенклатуры, характеристики, упаковки; количество штук; название, исполнение, артикул; точный штрихкод с источником; подтверждённая маркировка и документ. XLS «этик.xls» — образец одной этикетки, в нём нет ID заказа и строк, поэтому он не импортирует заказ.</p>
<form method="post" enctype="multipart/form-data" action="{{route('product-labels.upload')}}">@csrf
@if($order)<input type="hidden" name="order" value="{{$order->id}}">
@endif<label>Файл выгрузки<input type="file" name="export" accept=".json,application/json" required></label><label><input type="checkbox" name="reviewed" value="1" required> Проверил источник выгрузки, точное исполнение, упаковку и документ обязательной маркировки</label><button>Загрузить для предпросмотра</button></form>
@foreach($documents as $d)<a class="labels-link" href="{{\App\Filament\Pages\ProductLabels::getUrl(['document'=>$d->id,'order'=>$order?->id])}}">{{$d->snapshot['number']}} · выгрузка {{\Carbon\Carbon::parse($d->snapshot['exported_at'])->timezone('Europe/Minsk')->format('d.m.Y H:i')}} Минск</a>
@endforeach</details>
</x-filament-panels::page>
