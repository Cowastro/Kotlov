@if ($productAccessoryLinks->isNotEmpty())
<section class="flat-spacing" id="product-accessories" aria-labelledby="product-accessories-title" style="scroll-margin-top:100px">
 <div class="container">
  <div class="sect-heading type-2 text-center"><h2 id="product-accessories-title" class="s-title">Аксессуары и комплектующие для этой модели</h2><p>Приобретаются отдельно. Выберите нужную опцию для вашей установки.</p></div>
  <div class="tf-grid-layout tf-col-1 md-col-3 xl-col-4">
   @foreach ($productAccessoryLinks as $link)
    <div style="min-width:0;overflow-wrap:anywhere" data-product-accessory="{{ $link->accessory_product_id }}">
     <p class="text-caption-01 cl-text-2 mb-8">{{ $link->kind === 'option' ? 'Дополнительная опция' : 'Комплектующая' }} · {{ $link->compatibility_note }}</p>
     @include('partials.product-card',['product'=>$link->accessory])
    </div>
   @endforeach
  </div>
 </div>
</section>
@endif
@if ($compatibleModelLinks->isNotEmpty())
<section class="flat-spacing" id="compatible-models" aria-labelledby="compatible-models-title">
 <div class="container"><h2 id="compatible-models-title" class="s-title mb-3">Подходит к моделям</h2>
  <div class="tf-grid-layout tf-col-1 md-col-3 xl-col-4">
   @foreach ($compatibleModelLinks as $link)
    <div style="min-width:0;overflow-wrap:anywhere"><p class="text-caption-01 cl-text-2 mb-8">{{ $link->compatibility_note }}</p>@include('partials.product-card',['product'=>$link->product])</div>
   @endforeach
  </div>
 </div>
</section>
@endif
