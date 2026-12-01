<dl class="return-order__reference">
    <div><dt>Заказ</dt><dd>{{ $order->number }}</dd></div>
    @if ($order->evropochta_tracking_number)
        <div><dt>Трек доставки</dt><dd>{{ $order->evropochta_tracking_number }}</dd></div>
    @endif
</dl>
