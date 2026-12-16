@php
    $fields = $l['marking_resolved']['fields'];
    $missing = array_filter(\App\Services\ProductLabels\LabelMarking::REQUIRED, fn($k)=>blank($fields[$k] ?? null));
    $isFerrit = app(\App\Services\ProductLabels\LabelLibrary::class)->ferrit($l) && blank($fields['warranty']);
    $activeLine = old('line') === $l['line_key'];
@endphp
@if(empty($l['barcode']['code']))
<p>Нужен штрихкод этого исполнения в 1С. После регистрации обновите документ.</p>
@elseif($missing && $doc->source_task_id && $companyOptions && $l['package_key'] === \App\Services\Integrations\OneCBridge\OneCReferences::ZERO && $l['characteristic_key'] === \App\Services\Integrations\OneCBridge\OneCReferences::ZERO)
<details class="labels-fill" @if($activeLine) open @endif>
<summary style="color:#d97706;font-weight:600">Дозаполнить данные</summary>
<form method="post" class="labels-grid" action="{{route('product-labels.complete',$doc)}}" style="padding:14px 0">
@csrf
<input type="hidden" name="line" value="{{$l['line_key']}}">
<input type="hidden" name="nonce" value="{{(string)\Illuminate\Support\Str::uuid()}}">
<input type="hidden" name="fingerprint" value="{{$doc->fingerprint}}">
<input type="hidden" name="format" value="{{$preview['format']}}">
<input type="hidden" name="dpi" value="{{$preview['dpi']}}">
@if($order)<input type="hidden" name="order" value="{{$order->id}}">@endif
<label style="width:100%">Реквизиты для этого товара
<select required name="template" style="display:block;width:100%">
<option value="">Выберите изготовителя, страну и импортёра</option>
@foreach($companyOptions as $id=>$p)
<option value="{{$id}}" @selected($activeLine && old('template')===$id)>{{$p['compact']['maker_name']}} · {{$p['compact']['country']}} · {{$p['compact']['seller_name']}} (УНП {{$p['unp']}})</option>
@endforeach
</select></label>
<p class="label-meta">Адреса, налоговые номера и телефон загрузятся из 1С. При несовпадении реквизитов печать останется заблокированной.</p>
<label>Короткое название<input name="title" required maxlength="65" value="{{$activeLine ? old('title') : $l['name']}}"></label>
<label>Исполнение для 40 × 42<input name="spec" required maxlength="90" value="{{$activeLine ? old('spec') : $l['variant']}}" placeholder="Материал, толщина, диаметр"></label>
<label>Назначение<input name="purpose" required maxlength="150" value="{{$fields['purpose'] ?: ($activeLine ? old('purpose') : '')}}" @readonly(filled($fields['purpose']))></label>
<div x-data="{ferrit: @js($isFerrit && ($activeLine ? (bool)old('ferrit') : true))}">
@if($isFerrit)
<label><input type="checkbox" name="ferrit" value="1" x-model="ferrit" @checked(!$activeLine || old("ferrit"))> Феррит 430 · гарантия продавца 12 месяцев</label>
@endif
<label>Гарантия<input name="warranty" required maxlength="80" x-bind:readonly="ferrit || @js(filled($fields['warranty']))" x-effect="if(ferrit) $el.value='12 мес. (продавец)'; else if ($el.value==='12 мес. (продавец)') $el.value=''" value="{{$fields['warranty'] ?: ($activeLine ? old('warranty') : ($isFerrit ? '12 мес. (продавец)' : ''))}}"></label>
</div>
<label>Ссылка на паспорт или сайт изготовителя<input name="source" required type="url" maxlength="110" placeholder="https://" value="{{$activeLine ? old('source') : ''}}"></label>
<label><input type="checkbox" name="reviewed" value="1" required> Проверил товар, исполнение и источник. Подтверждаю запись только пустых настроенных полей в 1С и сохранение шаблона этой позиции для следующих заказов.</label>
<button class="labels-primary">Сохранить и перечитать из 1С</button>
</form>
</details>
@elseif($missing)
<p>Проверьте реквизиты в карточке 1С и обновите документ.</p>
@endif
