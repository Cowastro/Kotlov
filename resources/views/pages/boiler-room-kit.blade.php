@extends('layouts.amerce')

@section('title', 'Котельная под ключ '.($cityIn ?? 'в Минске').' — подбор комплекта за минуту | KOTLOV')
@section('description', 'Ответьте на несколько вопросов о доме — подберём котёл, бак, насосы, бойлер и дымоход из каталога KOTLOV с ценами и наличием. Всё в корзину одной кнопкой, монтажник перезвонит.')

@push('styles')
<style>
    .brk { padding: 28px 0 60px; }
    .brk__hero h1 { font-size: clamp(26px, 4vw, 40px); margin-bottom: 10px; }
    .brk__hero p { max-width: 760px; color: #5d6166; font-size: 16px; }
    .brk__steps { display: flex; flex-wrap: wrap; gap: 10px; margin: 14px 0 26px; padding: 0; list-style: none; color: #3d4146; font-size: 14px; }
    .brk__steps li { padding: 6px 12px; border-radius: 99px; background: #f4f4f4; }
    .brk__form { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 16px 20px; padding: 22px; border: 1px solid #e6e6e6; border-radius: 18px; background: #fff; }
    .brk__field label, .brk__field legend { display: block; margin-bottom: 7px; font-size: 14px; font-weight: 700; }
    .brk__field input[type=number], .brk__field select { width: 100%; min-height: 46px; padding: 9px 12px; border: 1px solid #dcdcdc; border-radius: 12px; background: #fff; }
    .brk__field fieldset { margin: 0; padding: 0; border: 0; }
    .brk__choices { display: flex; flex-wrap: wrap; gap: 8px; }
    .brk__choices label { display: inline-flex; align-items: center; gap: 6px; margin: 0; padding: 8px 12px; border: 1px solid #ddd; border-radius: 99px; font-size: 13px; font-weight: 500; cursor: pointer; }
    .brk__choices input { accent-color: #d9272e; }
    .brk__submit { grid-column: 1 / -1; display: flex; flex-wrap: wrap; align-items: center; gap: 14px; }
    .brk__submit .tf-btn { min-width: 260px; }
    .brk__error { grid-column: 1 / -1; padding: 10px 12px; border-radius: 10px; color: #b4232a; background: #fff0f1; font-size: 14px; }
    .brk__error[hidden], .brk__result[hidden], .brk__loading[hidden] { display: none !important; }
    .brk__loading { margin-top: 18px; color: #555; }
    .brk__summary { margin: 28px 0 14px; font-size: 15px; }
    .brk__variants { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 16px; }
    .brk-variant { display: flex; flex-direction: column; padding: 18px; border: 1px solid #e6e6e6; border-radius: 18px; background: #fff; }
    .brk-variant.is-optimal { border-color: #d9272e; box-shadow: 0 10px 28px rgba(217, 39, 46, .08); }
    .brk-variant__label { align-self: flex-start; margin-bottom: 12px; padding: 4px 10px; border-radius: 99px; color: #fff; background: #111; font-size: 12px; font-weight: 700; }
    .brk-variant.is-optimal .brk-variant__label { background: #d9272e; }
    .brk-item { display: grid; grid-template-columns: 52px 1fr auto; gap: 10px; align-items: center; padding: 10px 0; border-bottom: 1px solid #f0f0f0; }
    .brk-item img { width: 52px; height: 52px; border-radius: 8px; object-fit: contain; background: #f7f7f7; }
    .brk-item small { display: block; color: #7b7f84; font-size: 11px; }
    .brk-item a { color: #111; font-size: 13px; font-weight: 600; line-height: 1.3; }
    .brk-item__why { color: #5d6166; font-size: 11px; }
    .brk-item__price { font-size: 13px; font-weight: 800; white-space: nowrap; }
    .brk-note { margin-top: 10px; padding: 10px 12px; border-radius: 10px; background: #f6f6f6; font-size: 12px; }
    .brk-variant__totals { margin-top: auto; padding-top: 14px; font-size: 14px; }
    .brk-variant__totals div { display: flex; justify-content: space-between; gap: 10px; margin-bottom: 4px; }
    .brk-variant__totals strong { font-size: 18px; color: #DC4646; }
    .brk-variant__actions { display: grid; gap: 8px; margin-top: 12px; }
    .brk-lead { margin-top: 26px; padding: 20px; border-radius: 18px; background: #f6f6f6; }
    .brk-lead form { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 10px; }
    .brk-lead input { flex: 1 1 200px; min-height: 46px; padding: 9px 12px; border: 1px solid #dcdcdc; border-radius: 12px; }
    .brk-lead__ok { margin-top: 10px; color: #19723a; font-weight: 700; }
</style>
@endpush

@section('content')
<main id="wrapper" class="brk">
    <div class="container">
        <section class="brk__hero">
            <h1>Котельная под ключ</h1>
            <p>Расскажите о доме — соберём комплект из каталога: котёл, бак, насосы, бойлер и дымоход с актуальными ценами и наличием. Всё положите в корзину одной кнопкой, а монтажник позвонит и посчитает работу.</p>
            <ul class="brk__steps">
                <li>1. Ответьте на 6 вопросов</li>
                <li>2. Сравните 3 варианта</li>
                <li>3. В корзину или звонок монтажника</li>
            </ul>
        </section>

        <form class="brk__form" id="boilerRoomForm" data-url="{{ route('boiler-room-kit.build') }}" novalidate>
            <div class="brk__field">
                <label for="brkArea">Площадь дома, м²</label>
                <input id="brkArea" name="area" type="number" min="20" max="1500" step="1" placeholder="Например, 150" required>
            </div>
            <div class="brk__field">
                <label for="brkFloors">Этажей</label>
                <select id="brkFloors" name="floors">
                    <option value="1">1</option><option value="2">2</option><option value="3">3</option>
                </select>
            </div>
            <div class="brk__field">
                <fieldset><legend>Топливо</legend>
                    <div class="brk__choices">
                        @foreach($fuels as $value => $label)
                            <label><input type="radio" name="fuel" value="{{ $value }}" @checked($loop->first)> {{ $label }}</label>
                        @endforeach
                    </div>
                </fieldset>
            </div>
            <div class="brk__field">
                <fieldset><legend>Горячая вода</legend>
                    <div class="brk__choices">
                        @foreach($hotWater as $value => $label)
                            <label><input type="radio" name="hot_water" value="{{ $value }}" @checked($value === 'combi')> {{ $label }}</label>
                        @endforeach
                    </div>
                </fieldset>
            </div>
            <div class="brk__field">
                <fieldset><legend>Отопление</legend>
                    <div class="brk__choices">
                        @foreach($heating as $value => $label)
                            <label><input type="radio" name="heating" value="{{ $value }}" @checked($loop->first)> {{ $label }}</label>
                        @endforeach
                    </div>
                </fieldset>
            </div>
            <div class="brk__field">
                <fieldset><legend>Дымоход</legend>
                    <div class="brk__choices">
                        <label><input type="radio" name="has_chimney" value="0" checked> Нужен новый</label>
                        <label><input type="radio" name="has_chimney" value="1"> Уже есть</label>
                    </div>
                </fieldset>
            </div>
            <div class="brk__error" data-brk-error role="alert" hidden></div>
            <div class="brk__submit">
                <button type="submit" class="tf-btn btn-primary animate-btn">Собрать котельную</button>
                <small class="text-muted">Подбор рекомендательный: монтажник проверит схему на месте.</small>
            </div>
        </form>
        <div class="brk__loading" data-brk-loading hidden><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Подбираем котёл и обвязку…</div>

        <section class="brk__result" data-brk-result hidden aria-live="polite">
            <p class="brk__summary" data-brk-summary></p>
            <div class="brk__variants" data-brk-variants></div>
            <div class="brk-lead">
                <strong>Монтажник перезвонит</strong>
                <div>Он увидит выбранный комплект и ответы — посчитает монтаж и сроки.</div>
                <form data-brk-lead>
                    <input name="name" autocomplete="name" required maxlength="255" placeholder="Ваше имя">
                    <input name="phone" autocomplete="tel" inputmode="tel" required maxlength="50" placeholder="+375 (__) ___-__-__">
                    <button type="submit" class="tf-btn btn-outline-dark">Перезвоните мне</button>
                </form>
                <div class="brk-lead__ok" data-brk-lead-ok hidden></div>
            </div>
        </section>
    </div>
</main>
@endsection

@push('scripts')
<script>
(function () {
    'use strict';
    var form = document.getElementById('boilerRoomForm');
    if (!form) return;
    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    var result = document.querySelector('[data-brk-result]');
    var errorBox = form.querySelector('[data-brk-error]');
    var loadingBox = document.querySelector('[data-brk-loading]');
    var run = { id: null, token: null };
    var money = function (value) { return Number(value).toLocaleString('ru-RU', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' BYN'; };
    var el = function (tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined) n.textContent = text; return n; };

    function post(url, payload) {
        return fetch(url, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: JSON.stringify(payload)
        }).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                if (!response.ok) {
                    var first = data.errors && Object.values(data.errors)[0];
                    throw new Error(Array.isArray(first) ? first[0] : (data.message || 'Не удалось выполнить запрос. Попробуйте ещё раз.'));
                }
                return data;
            });
        });
    }

    function track(eventName, productId) {
        if (!run.id) return Promise.resolve();
        return post(@json(route('ai-selection.event')), { run_id: run.id, run_token: run.token, event: eventName, product_id: productId, step: 'results' }).catch(function () {});
    }

    function addAll(items, button) {
        button.disabled = true;
        button.textContent = 'Добавляем…';
        var chain = Promise.resolve();
        items.forEach(function (item) {
            chain = chain.then(function () {
                return post('/cart/add', { product_id: item.id, quantity: item.quantity || 1 }).then(function (data) {
                    track('cart_added', item.id);
                    var counters = document.querySelectorAll('.shop-cart .count, .cart-count');
                    counters.forEach(function (node) { if (data.count !== undefined) node.textContent = data.count; });
                });
            });
        });
        chain.then(function () {
            button.textContent = 'Комплект в корзине ✓';
            var cart = document.getElementById('shoppingCart');
            if (cart && window.bootstrap) window.bootstrap.Offcanvas.getOrCreateInstance(cart).show();
        }).catch(function (problem) {
            button.disabled = false;
            button.textContent = 'Всё в корзину';
            window.alert(problem.message);
        });
    }

    function render(data) {
        run.id = data.run_id; run.token = data.run_token;
        result.querySelector('[data-brk-summary]').textContent = data.summary || '';
        var host = result.querySelector('[data-brk-variants]');
        host.replaceChildren();
        if (!data.variants || !data.variants.length) {
            host.appendChild(el('div', 'brk-note', 'Готового комплекта в каталоге не нашлось — оставьте телефон, монтажник подберёт вручную.'));
        }
        (data.variants || []).forEach(function (variant) {
            var card = el('article', 'brk-variant' + (variant.role === 'optimal' ? ' is-optimal' : ''));
            card.appendChild(el('span', 'brk-variant__label', variant.label));
            variant.items.forEach(function (item) {
                var row = el('div', 'brk-item');
                var img = document.createElement('img'); img.src = item.image || ''; img.alt = ''; img.loading = 'lazy';
                row.appendChild(img);
                var info = el('div');
                info.appendChild(el('small', '', item.role));
                var link = el('a', '', item.name); link.href = item.url; link.target = '_blank'; link.rel = 'noopener';
                link.addEventListener('click', function () { track('product_opened', item.id); });
                info.appendChild(link);
                if (item.why) info.appendChild(el('div', 'brk-item__why', item.why));
                row.appendChild(info);
                row.appendChild(el('div', 'brk-item__price', item.price_formatted));
                card.appendChild(row);
            });
            (variant.notes || []).forEach(function (note) {
                var box = el('div', 'brk-note');
                box.appendChild(el('strong', '', note.title + ': '));
                box.appendChild(document.createTextNode(note.text + ' '));
                if (note.url) { var a = el('a', '', 'Открыть калькулятор →'); a.href = note.url; box.appendChild(a); }
                card.appendChild(box);
            });
            var totals = el('div', 'brk-variant__totals');
            var line = function (label, value, strong) { var r = el('div'); r.appendChild(el('span', '', label)); r.appendChild(el(strong ? 'strong' : 'span', '', value)); totals.appendChild(r); };
            line('Оборудование', money(variant.equipment_total), variant.total_from === null);
            line('Монтаж', variant.install_from !== null ? 'от ' + money(variant.install_from) : 'посчитает монтажник');
            if (variant.total_from !== null) line('Под ключ', 'от ' + money(variant.total_from), true);
            card.appendChild(totals);
            var actions = el('div', 'brk-variant__actions');
            if (variant.can_add_all) {
                var add = el('button', 'tf-btn btn-primary', 'Всё в корзину');
                add.type = 'button';
                add.addEventListener('click', function () { addAll(variant.items, add); });
                actions.appendChild(add);
            }
            var call = el('button', 'tf-btn btn-outline-dark', 'Обсудить с монтажником');
            call.type = 'button';
            call.addEventListener('click', function () { document.querySelector('[data-brk-lead] input').focus(); });
            actions.appendChild(call);
            card.appendChild(actions);
            host.appendChild(card);
        });
        result.hidden = false;
        result.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        errorBox.hidden = true;
        var data = new FormData(form);
        var payload = {
            area: Number(data.get('area')), floors: Number(data.get('floors')), fuel: data.get('fuel'),
            hot_water: data.get('hot_water'), heating: data.get('heating'), has_chimney: data.get('has_chimney') === '1',
            page_url: window.location.href
        };
        if (!payload.area) { errorBox.textContent = 'Укажите площадь дома.'; errorBox.hidden = false; return; }
        loadingBox.hidden = false;
        form.querySelector('[type=submit]').disabled = true;
        post(form.dataset.url, payload).then(render).catch(function (problem) {
            errorBox.textContent = problem.message; errorBox.hidden = false;
        }).finally(function () {
            loadingBox.hidden = true;
            form.querySelector('[type=submit]').disabled = false;
        });
    });

    var lead = document.querySelector('[data-brk-lead]');
    lead.addEventListener('submit', function (event) {
        event.preventDefault();
        var ok = document.querySelector('[data-brk-lead-ok]');
        if (!run.id) { ok.hidden = false; ok.textContent = 'Сначала соберите котельную.'; return; }
        var data = new FormData(lead);
        post(@json(route('ai-selection.contact')), { run_id: run.id, run_token: run.token, name: data.get('name'), phone: data.get('phone') }).then(function (response) {
            ok.textContent = response.message || 'Спасибо! Перезвоним.'; ok.hidden = false; lead.hidden = true;
        }).catch(function (problem) { ok.textContent = problem.message; ok.hidden = false; });
    });
})();
</script>
@endpush
