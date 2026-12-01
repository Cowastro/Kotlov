@unless (isset($returnSubmitUrl))
    @push('styles')
        <link rel="stylesheet" href="{{ asset('assets/css/customer-return.css') }}?v={{ filemtime(public_path('assets/css/customer-return.css')) }}">
    @endpush
@endunless
<section class="return-order return-order__body {{ isset($returnSubmitUrl) ? '' : 'order-card mb-24' }}" id="order-return" aria-labelledby="order-return-heading">
    @unless (isset($returnSubmitUrl))
        <h2 class="return-order__heading" id="order-return-heading">Возврат через Европочту</h2>
        @include('pages.partials.order-return-reference')
    @endunless
    @if (session('order_return_label'))
        <p class="return-order__notice" role="status">{{ session('order_return_label') }}</p>
    @endif

    @foreach ($returnRequests as $returnRequest)
        <article class="return-order__panel return-order__history">
            <div class="return-order__status"><strong>{{ $returnRequest->label() }}</strong><time datetime="{{ $returnRequest->created_at->toDateString() }}">{{ $returnRequest->created_at->format('d.m.Y') }}</time></div>
            <ul>
                @foreach ($returnRequest->items as $item)
                    <li>{{ $item['name'] }} · {{ $item['quantity'] }} шт.</li>
                @endforeach
            </ul>
            @if ($returnRequest->tracking_number)
                <p>Трек-номер <strong>{{ $returnRequest->tracking_number }}</strong></p>
            @endif
            @if ($returnRequest->status === 'ready')
                <p>Упакуйте товар и сдайте посылку в отделении {{ $returnRequest->branch_label }}. Доставку оплачивает {{ $returnRequest->shop_pays_shipping ? 'магазин' : 'покупатель' }}.</p>
                <a class="tf-btn btn-white btn-stroke" href="{{ $returnLabelUrls[$returnRequest->id] ?? route('account.orders.returns.label', [$order, $returnRequest]) }}">Скачать этикетку</a>
            @endif
            @if ($returnRequest->refund_amount)
                <p>Возвращено {{ number_format((float) $returnRequest->refund_amount, 2, ',', ' ') }} BYN · {{ $returnRequest->closed_at->format('d.m.Y') }}</p>
            @endif
            @if ($returnRequest->resolution)
                <p>{{ $returnRequest->resolution }}</p>
            @endif
        </article>
    @endforeach

    @if ($showReturnForm)
        <form class="return-order__form" method="POST" action="{{ $returnSubmitUrl ?? route('account.orders.returns.store', $order) }}">
            @csrf
            @if ($errors->any())
                <ul role="alert" class="return-order__notice return-order__notice--error">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            @endif
            <fieldset class="return-order__panel">
                <legend>Товары к возврату</legend>
                @foreach ($order->items as $item)
                    @if (isset($returnQuantities[$item->id]))
                        <div class="return-order__item">
                            <label for="return-quantity-{{ $item->id }}">
                                <span>{{ $item->product_name }}</span>
                                <small>Доступно к возврату: {{ $returnQuantities[$item->id] }} шт.</small>
                            </label>
                            <div>
                                <label class="return-order__quantity-label" for="return-quantity-{{ $item->id }}">Кол-во</label>
                                <input class="form-control" id="return-quantity-{{ $item->id }}" type="number" inputmode="numeric" name="quantities[{{ $item->id }}]" min="0" max="{{ $returnQuantities[$item->id] }}" value="{{ old('quantities.'.$item->id, 0) }}">
                            </div>
                        </div>
                    @endif
                @endforeach
            </fieldset>
            <fieldset class="return-order__panel">
                <legend>Детали возврата</legend>
                @if ($returnBranches !== [])
                    <div class="return-order__field">
                        <label for="return-branch">Отделение сдачи Европочты</label>
                        <select class="form-select" id="return-branch" name="branch_id">
                            <option value="">Согласовать с менеджером</option>
                            @foreach ($returnBranches as $id => $label)
                                <option value="{{ $id }}" @selected((string) old('branch_id', $order->evropochta_quote['store_id_finish'] ?? '') === (string) $id)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
                <div class="return-order__field">
                    <label for="return-reason">Причина возврата</label>
                    <textarea required class="form-control" id="return-reason" name="reason" rows="3" maxlength="1500" placeholder="Кратко опишите причину">{{ old('reason') }}</textarea>
                </div>
            </fieldset>
            <details class="return-order__bank" @if ($errors->hasAny(['refund_holder', 'refund_iban'])) open @endif>
                <summary>Реквизиты для перевода на счёт <small>Необязательно</small></summary>
                <div class="return-order__bank-content">
                    <p>Укажите ФИО и IBAN, если согласовали с магазином банковский перевод.</p>
                    <div class="return-order__field">
                        <label for="return-holder">ФИО владельца счёта</label>
                        <input class="form-control" id="return-holder" name="refund_holder" type="text" maxlength="150" autocomplete="off">
                    </div>
                    <div class="return-order__field">
                        <label for="return-iban">IBAN белорусского счёта</label>
                        <input class="form-control" id="return-iban" name="refund_iban" type="text" maxlength="40" autocapitalize="characters" spellcheck="false" autocomplete="off">
                    </div>
                </div>
            </details>
            <div class="return-order__actions">
                <button type="submit" class="tf-btn animate-btn">Отправить заявку</button>
                <a href="{{ route('customer-returns.index') }}">Условия возврата</a>
            </div>
        </form>
    @elseif ($returnQuantities !== [])
        <div class="return-order__actions">
            <a class="tf-btn btn-white btn-stroke" href="{{ route('account.orders.show', [$order, 'return' => 1]) }}#order-return">Вернуть товар</a>
            <a href="{{ route('customer-returns.index') }}">Условия возврата</a>
        </div>
    @endif
</section>
