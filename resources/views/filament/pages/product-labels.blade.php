<x-filament-panels::page>
<style>.labels-box{padding:18px;border:1px solid #9995;border-radius:12px;margin-bottom:16px}.labels-box input,.labels-box select{color:#111;background:#fff;padding:8px;border:1px solid #aaa;border-radius:6px;max-width:100%}.labels-box button,.labels-link{display:inline-block;background:#f4f4f5;color:#27272a;padding:9px 14px;border:0;border-radius:8px;cursor:pointer;margin:4px}.labels-grid{display:flex;flex-wrap:wrap;gap:12px;align-items:end}.labels-alert{padding:12px;border-left:3px solid #df4145;margin:8px 0}.label-line{padding:14px 0;border-bottom:1px solid #9994}.label-id{font-size:11px;overflow-wrap:anywhere;opacity:.7}.labels-box label{display:block}.labels-search label>select{display:block;margin-top:5px}.label-preview{background:white;color:black;border:1px dashed #aaa;position:relative;flex-shrink:0;box-sizing:border-box}.label-preview .txt{position:absolute;top:1.5mm;left:1.5mm;white-space:nowrap;line-height:1.14}.label-preview .digits{position:absolute;bottom:1mm;width:100%;text-align:center;font-size:7pt}.labels-scroll{overflow:auto}.labels-intro{display:flex;gap:14px;align-items:flex-start;margin-bottom:12px}.labels-intro h2,.labels-box h2{font-size:18px;font-weight:650;margin-bottom:6px}.labels-intro p,.labels-muted{color:#71717a;font-size:14px}.labels-icon{display:grid;place-items:center;width:42px;height:42px;border-radius:12px;background:#df414512;color:#df4145;font-size:25px}.labels-steps{font-size:12px;color:#71717a;margin-top:8px}.labels-steps span{margin:0 10px}.labels-box .labels-primary{background:#df4145;color:white}.labels-number{flex:1;min-width:190px;max-width:440px}.labels-number input{display:block;width:100%;margin-top:5px}.labels-filters{flex-basis:100%}.labels-box summary{cursor:pointer;font-size:14px}.labels-filters .labels-grid{margin-top:12px}.labels-result{display:flex;justify-content:space-between;align-items:center;gap:12px;border-top:1px solid #9993;padding:14px 0}.labels-result p{font-size:13px;color:#71717a;margin-top:3px}.labels-results{margin-top:14px}.labels-diagnostics>.labels-box{margin-top:14px}.dark .labels-box button,.dark .labels-link{background:#3f3f46;color:#fafafa}.dark .labels-box .labels-primary{background:#df4145}.labels-box input[type=checkbox]{width:auto}@media(max-width:600px){.labels-result{align-items:flex-start;flex-direction:column}.labels-number{max-width:none}.labels-search .labels-grid>button{margin:0;min-height:40px}.labels-steps span{margin:0 4px}}</style>
<div class="labels-intro"><span class="labels-icon" aria-hidden="true"><x-heroicon-o-printer style="width:24px;height:24px" /></span><div><h2>Товарные этикетки из 1С</h2><p>Найдите документ, проверьте позиции и подготовьте PDF для печати.</p><div class="labels-steps">1. Номер документа <span>→</span> 2. Предпросмотр <span>→</span> 3. PDF</div></div></div>
<p>Один PDF на комплект, одна этикетка на каждую штуку. Масштаб печати 100%, без «Вписать». Заказы, цены, остатки и статусы не изменяются. Выдача PDF не означает физическую печать.</p>
@if($order)<div class="labels-box">Заказ CRM: <a href="{{ \App\Filament\Resources\Orders\OrderResource::getUrl('view',['record'=>$order->id]) }}">{{ $order->number }}</a> · 1С {{ $order->onec_order_number ?: ($order->onec_order_guid ?: 'не связан') }}.</div>
@endif
@if($errors->any())<div class="labels-alert" role="alert">
@foreach($errors->all() as $message)<p>{{ $message }}</p>
@endforeach</div>
@endif
@if($error)<div class="labels-alert">{{ $error }}</div>
@endif
<div class="labels-box labels-search"><h2>Найти документ</h2>
<form method="post" action="{{route('product-labels.lookup')}}" class="labels-grid">@csrf
<label>Документ<select name="document_type"><option value="shipment" @selected($documentType==='shipment')>Из реализации</option><option value="order" @selected($documentType==='order')>Из заказа</option></select></label>
@if($order)<input type="hidden" name="order" value="{{$order->id}}">@endif
<label class="labels-number">Номер документа<input name="number" value="{{$number}}" maxlength="40" placeholder="Например, 2186" required autocomplete="off"></label>
<button class="labels-primary">Найти</button>
<details class="labels-filters"><summary>Дата и организация</summary><div class="labels-grid">
<label>С даты<input type="date" name="from" value="{{request('from')}}"></label><label>По дату<input type="date" name="to" value="{{request('to')}}"></label>
<label>Организация<select name="organization"><option value="">Все доступные</option>@foreach($organizations as $o)<option value="{{$o->ref_key}}" @selected(request('organization')===$o->ref_key)>{{$o->description}}</option>@endforeach</select></label>
</div></details></form>
<p class="labels-muted">Введите номер, например 2186. По умолчанию поиск за текущий год. Если совпадений несколько, выберите документ по дате и организации.</p>
</div>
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
@if($task)<div class="labels-box"><h2>{{data_get($task->payload,'label_entity')==='Document_РеализацияТоваровУслуг' ? 'Реализация' : 'Документ 1С'}} · {{$task->statusLabel()}}</h2><a class="labels-link" href="{{url()->full()}}">Обновить статус</a><p>Обновите страницу после ответа агента. Ошибка: {{$task->error ?: 'нет'}}. Доставка/ошибка — не подтверждение данных.</p>
@if(data_get($task->payload,'refresh_task_id'))
<a class="labels-link" href="{{\App\Filament\Pages\ProductLabels::getUrl(['document'=>$doc?->id,'task'=>$task->payload['refresh_task_id']])}}">Проверить обратное чтение после записи</a>
@endif
@if(data_get($task->payload,'parts.label_orders.code')===200)<a class="labels-link" href="{{route('product-labels.raw',$task)}}">Исходный ответ 1С</a>
@endif
@if(data_get($task->payload,'parts.label_orders.code')===200)
@if(data_get($task->payload,'label_document_key'))
@if($labelTemplates && !data_get($task->payload,'label_template_key'))<form method="post" action="{{route('product-labels.template',$task)}}">@csrf<label>Тип кода из штатного шаблона 1С<select name="template_key" required><option value="">Выберите шаблон явно</option>@foreach($labelTemplates as $template)<option value="{{$template['Ref_Key']}}">{{$template['Description']}} · {{$template['ТипШтрихкода']}}</option>@endforeach</select></label><p>Это выбор кодировки для этого предпросмотра, без изменения шаблона или карточек 1С. Состав и выбранный шаблон будут перечитаны.</p><button>Прочитать с выбранным шаблоном</button></form>@endif
<form method="post" action="{{route('product-labels.consume',$task)}}">@csrf<button>Подготовить из полного ответа 1С</button></form>
@else
@if($readOrders && $labelMetadata)
@foreach($readOrders as $readOrder)<div class="labels-result"><div><strong>{{$readOrder['Number']}}</strong><p>{{\Carbon\Carbon::parse($readOrder['Date'])->format('d.m.Y')}} · {{$organizations->firstWhere('ref_key',$readOrder['Организация_Key']??'')?->description ?: '1С'}} · {{count($readOrder['Товары']??[])}} строк</p></div><form method="post" action="{{route('product-labels.details',$task)}}">@csrf<input type="hidden" name="document_key" value="{{$readOrder['Ref_Key']}}"><input type="hidden" name="metadata" value="{{$labelMetadata->id}}"><button class="labels-primary">Проверить позиции и штрихкоды</button></form></div>@endforeach
@elseif(!$readOrders)<p>Ответ 1С не содержит подходящего документа.</p>
@endif
<details><summary>Технические параметры чтения</summary><form method="post" action="{{route('product-labels.details',$task)}}">@csrf<label>ID документа из ответа 1С<input name="document_key" required></label><label>Номер успешного чтения метаданных<input name="metadata" type="number" required></label><button>Прочитать все данные строк и точные штрихкоды</button></form><p>Поля и реестр выбираются только из полученных метаданных этой 1С. Если их нет в REST, будет показан недостающий контракт. Унаследованные коды не используются.</p></details>
@endif
@endif
</div>
@endif
<details class="labels-box"><summary>Загрузить выгрузку из 1С</summary><p>Если нужные поля ещё не опубликованы в OData: JSON по контракту v1 (пример приложен к PR). Поля строки: ID номенклатуры, характеристики, упаковки; количество штук; название, исполнение, артикул; точный штрихкод с источником; подтверждённая маркировка и документ. XLS «этик.xls» — образец одной этикетки, в нём нет ID заказа и строк, поэтому он не импортирует заказ.</p>
<form method="post" enctype="multipart/form-data" action="{{route('product-labels.upload')}}">@csrf
@if($order)<input type="hidden" name="order" value="{{$order->id}}">
@endif<label>Файл выгрузки<input type="file" name="export" accept=".json,application/json" required></label><label><input type="checkbox" name="reviewed" value="1" required> Проверил источник выгрузки, точное исполнение, упаковку и документ обязательной маркировки</label><button>Загрузить для предпросмотра</button></form>
@foreach($documents as $d)<a class="labels-link" href="{{\App\Filament\Pages\ProductLabels::getUrl(['document'=>$d->id,'order'=>$order?->id])}}">{{$d->snapshot['number']}} · выгрузка {{\Carbon\Carbon::parse($d->snapshot['exported_at'])->timezone('Europe/Minsk')->format('d.m.Y H:i')}} Минск</a>
@endforeach</details>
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
<div class="labels-box"><form method="post" action="{{route('product-labels.refresh',$doc)}}">@csrf<button>Обновить реквизиты и состав из 1С</button></form><h2>Предпросмотр · {{$preview['document']['number']}}</h2><p>{{$preview['document']['source']}} · выгрузка {{\Carbon\Carbon::parse($preview['document']['exported_at'])->timezone('Europe/Minsk')->format('d.m.Y H:i')}} Минск</p><form method="get" class="labels-grid"><input type="hidden" name="document" value="{{$doc->id}}">
@if($order)<input type="hidden" name="order" value="{{$order->id}}">
@endif<label>Формат<select name="format"><option value="40x42" @selected($preview['format']==='40x42')>40 × 42 мм</option><option value="70x100" @selected($preview['format']==='70x100')>70 × 100 мм · расширенный</option></select></label><label>Принтер<select name="dpi">
@foreach([203,300,600] as $dpi)<option @selected($dpi===$preview['dpi'])>{{$dpi}}</option>
@endforeach</select></label><button>Обновить предпросмотр</button></form>
@foreach($preview['errors'] as $message)<div class="labels-alert">{{$message}}</div>
@endforeach
<form method="post" action="{{route('product-labels.issue',$doc)}}">@csrf<input type="hidden" name="fingerprint" value="{{$preview['fingerprint']}}"><input type="hidden" name="format" value="{{$preview['format']}}"><input type="hidden" name="dpi" value="{{$preview['dpi']}}"><input type="hidden" name="nonce" value="{{(string)\Illuminate\Support\Str::uuid()}}">
@if($order)<input type="hidden" name="order" value="{{$order->id}}">
@endif
@foreach($preview['rows'] as $l)<div class="label-line"><label><input type="checkbox" name="selected[]" value="{{$l['line_key']}}" checked> <strong>{{$l['name']}}</strong> · {{$l['variant']}} · {{$l['article']}} · {{$l['quantity']}} шт. = {{$l['quantity']}} этикеток</label><p class="label-id">Строка {{$l['line_key']}} · Номенклатура {{$l['item_key']}} · Характеристика {{$l['characteristic_key']}} · Упаковка {{$l['package_key']}}</p>
<details><summary>Изготовитель, импортёр и сведения этикетки</summary>
@foreach(\App\Services\ProductLabels\LabelMarking::FIELDS as $key=>$caption)<p><strong>{{$caption}}:</strong> {{$l['marking_resolved']['fields'][$key] ?: 'не заполнено'}} <small>{{$l['marking_resolved']['sources'][$key]}}</small></p>
@endforeach</details>
@if($l['errors'])
<details class="labels-alert"><summary>Что мешает печати: {{count($l['errors'])}}</summary><ul>@foreach($l['errors'] as $e)<li>{{$e}}</li>@endforeach</ul></details>
@if(empty($l['barcode']['code']))<details><summary>Предложить создание штрихкода</summary><p>Сначала проверьте реестр штрихкодов 1С для этих трёх ID. Если кода действительно нет, зарегистрируйте новый внутренний код у ответственного в 1С и выгрузите его с точной связью. Это отдельное действие, не EAN из артикула. Код базового товара использовать нельзя. KOTLOV не записывает выдуманный EAN и не меняет 1С из печати.</p><p>Заявка на внутренний код: {{$l['item_key']}} / {{$l['characteristic_key']}} / {{$l['package_key']}}.</p></details>
@endif
@endif
@if(isset($l['layout'],$l['text']))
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
</div></div>@if(isset($b['styles']))<p>Внутренняя наклейка. Укороченный код 9,6 мм вне стандарта GS1. Проверьте сканером одну этикетку перед тиражом.</p>@endif<p>{{$b['type']}} · модуль {{$b['dots']}} точек · ширина с полями {{round($b['width'],2)}} мм. Источник: {{$l['barcode']['evidence']}}</p>
@elseif(isset($l['preview_text']))
@php($w=$preview['format']==='40x42'?40:70)
@php($h=$preview['format']==='40x42'?42:100)
<p><strong>Неполный предпросмотр. Размещение штрихкода не подтверждено, печать заблокирована.</strong></p>
<div class="labels-scroll"><div class="label-preview" style="width:{{$w}}mm;height:{{$h}}mm">
@foreach($l['preview_text'] as $j=>$t)<div style="position:absolute;left:1.5mm;top:{{1.5+$j*($w===40?5.5:8)*1.25*25.4/72}}mm;font-size:{{$w===40?5.5:8}}pt;line-height:1;white-space:nowrap;font-weight:{{$j===0?'bold':'normal'}}">{{$t}}</div>@endforeach
<div style="position:absolute;bottom:4mm;left:1.5mm;right:1.5mm;height:{{$w===40?8:23}}mm;border:1px dashed #aaa;display:grid;place-items:center;font-size:{{$w===40?5:8}}pt">Штрихкод не размещён — см. причину выше</div><div class="digits">{{$l['barcode']['code'] ?? ''}}</div>
</div></div>
@endif</div>
@endforeach
<label><input type="checkbox" name="reviewed" value="1" required> Сверил строки, количество, источник/дату, коды и обязательные сведения. Выбранные строки печатаются полностью; проблемные не пропускаются.</label><button @disabled(count($preview['errors'])>0 || collect($preview['rows'])->every(fn($row)=>!empty($row['errors'])))>Перечитать 1С и подготовить PDF выбранного комплекта</button><p>По умолчанию выбраны все строки. Чтобы печатать только часть, снимите выбор явно. Повторный клик выдаёт тот же комплект.</p>
@if($batches->isNotEmpty())<label>Явная повторная печать<select name="reprint_of"><option value="">Первичная печать</option>
@foreach($batches as $batch)<option value="{{$batch->id}}">Повтор комплекта №{{$batch->id}} · {{$batch->created_at->timezone('Europe/Minsk')->format('d.m H:i')}}</option>
@endforeach</select></label>
@endif</form></div>
@endif
@if($preview && $doc->source_task_id)
<div class="labels-box"><h2>Заполнить недостающие данные в номенклатуре 1С</h2><p>Только пустые реквизиты. Подготовленные значения не участвуют в этикетке до записи и обратного чтения. Для ссылочного поля нужен GUID существующего справочника, не выдуманное название.</p>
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
</div>
@endif
</x-filament-panels::page>
