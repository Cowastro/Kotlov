@extends('layouts.amerce')

@section('title', 'Возврат товара и денег — KOTLOV')

@section('content')
<main class="container py-4">
    <div class="row g-4">
        <div class="col-lg-6">
            <h1 class="mb-3">Возврат товара</h1>
            <p class="mb-3">Для заказа, полученного через Европочту, подайте заявку в личном кабинете или найдите заказ ниже.</p>
            <a class="tf-btn btn-white btn-stroke mb-4" href="{{ route('account') }}">Перейти в личный кабинет</a>

            <section id="return-form" class="border rounded-3 p-3 p-md-4" aria-labelledby="return-form-title">
                <h2 class="h5 mb-3" id="return-form-title">Возврат по номеру заказа</h2>
                @if (session('return_access_sent'))
                    <p class="mb-3" role="status">Если данные совпали, мы отправили ссылку на email из заказа. Если в заказе нет почты, выберите СМС.</p>
                @endif
                @if (session('return_sms_sent') || $errors->has('phone_code'))
                    <form method="POST" action="{{ route('customer-returns.confirm-phone') }}" class="mb-4">
                        @csrf
                        <p class="mb-2">Если данные совпали, код придёт на телефон из заказа.</p>
                        <label class="form-label" for="return-phone-code">Код из СМС</label>
                        <input class="form-control mb-2" id="return-phone-code" name="phone_code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required>
                        @error('phone_code')<p role="alert" class="mb-2 text-danger">{{ $message }}</p>@enderror
                        <button class="tf-btn animate-btn" type="submit">Подтвердить телефон</button>
                    </form>
                @endif
                <form method="POST" action="{{ route('customer-returns.send-access') }}">
                    @csrf
                    <label class="form-label" for="return-order">Номер заказа KOTLOV</label>
                    <input class="form-control mb-2" id="return-order" name="order_number" value="{{ old('order_number') }}" placeholder="ORD-2026-0000" maxlength="50" required>
                    @error('order_number')<p role="alert" class="text-danger mb-2">{{ $message }}</p>@enderror
                    <label class="form-label" for="return-track">Трек-номер полученной посылки</label>
                    <input class="form-control mb-2" id="return-track" name="tracking_number" value="{{ old('tracking_number') }}" placeholder="BY000000000000" maxlength="14" required>
                    @error('tracking_number')<p role="alert" class="text-danger mb-2">{{ $message }}</p>@enderror
                    <label class="form-label" for="return-phone">Телефон из заказа для СМС</label>
                    <input class="form-control mb-2" id="return-phone" name="phone" type="tel" autocomplete="tel" maxlength="30" placeholder="+375 (__) ___-__-__">
                    @error('phone')<p role="alert" class="text-danger mb-2">{{ $message }}</p>@enderror
                    <div class="d-flex flex-wrap gap-2 mt-3">
                        <button class="tf-btn animate-btn" type="submit" name="access_method" value="phone">Получить СМС</button>
                        <button class="tf-btn btn-white btn-stroke" type="submit" name="access_method" value="email">Получить ссылку на email</button>
                    </div>
                </form>
            </section>
        </div>
        <section class="col-lg-6" aria-labelledby="return-conditions">
            <h2 class="h4 mb-3" id="return-conditions">Условия возврата</h2>
            <p class="mb-3">Непродовольственный товар надлежащего качества можно вернуть или обменять в течение 14 дней с момента получения, если он не был в употреблении, сохранил потребительские свойства и у вас есть подтверждение покупки. Для некоторых товаров действуют исключения из установленного законодательством перечня.</p>
            <p class="mb-3">Если выявили недостаток или получили другой товар, опишите проблему в заявке. Для таких обращений действуют отдельные правила.</p>
            <h3 class="h5 mt-4 mb-2">Как отправить товар</h3>
            <p class="mb-3">Выберите позиции, укажите количество и причину возврата. После рассмотрения мы сообщим, кто оплачивает пересылку, и подготовим этикетку для сдачи в Европочту. Сохраните чек об отправке.</p>
            <h3 class="h5 mt-4 mb-2">Как вернутся деньги</h3>
            <p class="mb-3">Возврат оформляет KOTLOV. Если согласован перевод на банковский счёт, укажите получателя и IBAN в заявке. Статус «Деньги возвращены» появится после подтверждения выплаты.</p>
            <p class="mb-2">Если у вас другой способ доставки или вы не можете получить код, <a class="text-decoration-underline" href="{{ route('contacts') }}">свяжитесь с магазином</a>.</p>
            <p><a class="text-decoration-underline" href="https://pravo.by/document/?guid=3871&amp;p0=H10200090">Закон Республики Беларусь «О защите прав потребителей»</a></p>
        </section>
    </div>
</main>
@endsection
