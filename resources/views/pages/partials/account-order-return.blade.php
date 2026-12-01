<section class="order-card mb-24" id="order-return" aria-labelledby="order-return-heading">
    <h5 class="mb-20" id="order-return-heading">Возврат через Европочту</h5>
    <p class="mb-3">Заказ {{ $order->number }}@if ($order->evropochta_tracking_number) · трек доставки {{ $order->evropochta_tracking_number }}@endif</p>
    @if (session('order_return_label'))
        <p class="order-payment-note" role="status">{{ session('order_return_label') }}</p>
    @endif

    @foreach ($returnRequests as $returnRequest)
        <div class="border-bottom pb-3 mb-3">
            <p class="mb-2"><strong>{{ $returnRequest->label() }}</strong> · {{ $returnRequest->created_at->format('d.m.Y') }}</p>
            <ul class="mb-2">
                @foreach ($returnRequest->items as $item)
                    <li>{{ $item['name'] }} · {{ $item['quantity'] }} шт.</li>
                @endforeach
            </ul>
            @if ($returnRequest->tracking_number)
                <p class="mb-2">Трек-номер {{ $returnRequest->tracking_number }}</p>
            @endif
            @if ($returnRequest->status === 'ready')
                <p class="mb-2">Упакуйте товар и сдайте посылку в отделении {{ $returnRequest->branch_label }}. Доставку оплачивает {{ $returnRequest->shop_pays_shipping ? 'магазин' : 'покупатель' }}.</p>
                <a class="tf-btn btn-white btn-stroke mt-2" href="{{ $returnLabelUrls[$returnRequest->id] ?? route('account.orders.returns.label', [$order, $returnRequest]) }}">Скачать этикетку</a>
            @endif
            @if ($returnRequest->refund_amount)
                <p>Возвращено {{ number_format((float) $returnRequest->refund_amount, 2, ',', ' ') }} BYN · {{ $returnRequest->closed_at->format('d.m.Y') }}</p>
            @endif
            @if ($returnRequest->resolution)
                <p>{{ $returnRequest->resolution }}</p>
            @endif
        </div>
    @endforeach

    @if ($showReturnForm)
        <form method="POST" action="{{ $returnSubmitUrl ?? route('account.orders.returns.store', $order) }}">
            @csrf
            @if ($errors->any())
                <ul role="alert" class="order-payment-note order-payment-note--error mb-3">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif
            <fieldset class="mb-3">
                <legend class="fs-6">Количество к возврату</legend>
                @foreach ($order->items as $item)
                    @if (isset($returnQuantities[$item->id]))
                        <div class="d-flex align-items-center gap-3 mb-2">
                            <label class="flex-grow-1" for="return-quantity-{{ $item->id }}">{{ $item->product_name }} (до {{ $returnQuantities[$item->id] }} шт.)</label>
                            <input class="form-control" style="width: 5rem" id="return-quantity-{{ $item->id }}" type="number" inputmode="numeric" name="quantities[{{ $item->id }}]" min="0" max="{{ $returnQuantities[$item->id] }}" value="{{ old('quantities.'.$item->id, 0) }}">
                        </div>
                    @endif
                @endforeach
            </fieldset>
            @if ($returnBranches !== [])
                <label class="form-label" for="return-branch">Отделение, куда вы принесёте посылку</label>
                <select class="form-select mb-3" id="return-branch" name="branch_id">
                    <option value="">Согласовать с менеджером</option>
                    @foreach ($returnBranches as $id => $label)
                        <option value="{{ $id }}" @selected((string) old('branch_id', $order->evropochta_quote['store_id_finish'] ?? '') === (string) $id)>{{ $label }}</option>
                    @endforeach
                </select>
            @endif
            <label class="form-label" for="return-reason">Причина возврата</label>
            <textarea required class="form-control mb-3" id="return-reason" name="reason" rows="3" maxlength="1500">{{ old('reason') }}</textarea>
            <fieldset class="mb-3">
                <legend class="fs-6">Реквизиты для перевода на счёт</legend>
                <p class="mb-2">Заполните оба поля, если согласован банковский перевод. Для возврата исходным способом оставьте поля пустыми.</p>
                <label class="form-label" for="return-holder">ФИО владельца счёта</label>
                <input class="form-control mb-2" id="return-holder" name="refund_holder" type="text" maxlength="150" autocomplete="off">
                <label class="form-label" for="return-iban">IBAN белорусского счёта</label>
                <input class="form-control" id="return-iban" name="refund_iban" type="text" maxlength="40" autocapitalize="characters" spellcheck="false" autocomplete="off">
            </fieldset>
            <button type="submit" class="tf-btn animate-btn">Отправить заявку</button>
        </form>
    @elseif ($returnQuantities !== [])
        <a class="tf-btn btn-white btn-stroke" href="{{ route('account.orders.show', [$order, 'return' => 1]) }}#order-return">Вернуть товар</a>
        <a class="ms-2 text-decoration-underline" href="{{ route('customer-returns.index') }}">Условия возврата</a>
    @endif
</section>
