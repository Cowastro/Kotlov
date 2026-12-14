(() => {
    const root = document.querySelector('[data-duty-selector]');
    if (!root) return;
    const data = JSON.parse(document.getElementById('duty-data').textContent);
    // Keep the last calculated inputs, not edits that have not been submitted.
    const checkedInput = Object.fromEntries(new FormData(root.querySelector('.duty-input')));
    const memory = window.PumpCheckMemory;
    const filterPanel = root.querySelector('[data-duty-filter-panel]');
    const mobile = matchMedia('(max-width: 700px)');
    if (mobile.matches) filterPanel.open = false;
    mobile.addEventListener('change', event => { filterPanel.open = !event.matches; });
    root.querySelector('.duty-input [name=q]').addEventListener('keydown', event => {
        if (event.key === 'Enter') {
            event.preventDefault();
            root.querySelector('.duty-input [name=h]').focus();
        }
    });
    root.querySelector('[name=tip]').addEventListener('change', event => {
        const form = event.target.form;
        const current = new FormData(form);
        const params = new URLSearchParams();
        // Preserve the duty point, not the previous type's dimensions or selected SKU.
        for (const key of ['tip', 'mode', 'q', 'h', 'qunit', 'hunit', 'hz', 'sort']) {
            const value = current.get(key);
            if (value !== null && value !== '') params.set(key, value);
        }
        params.set('hydraulic', root.querySelector('[data-duty-show-all]').checked ? 'all' : 'passes');
        params.set('run', ['q', 'h'].every(key => Number(params.get(key)) > 0) ? '1' : '0');
        location.assign(`${form.action}?${params}`);
    });
    root.querySelector('[name=brand]').addEventListener('change', event => {
        const toggle = root.querySelector('[type=checkbox][name=include_imp]');
        if (event.target.value === 'IMP PUMPS' && toggle) toggle.checked = true;
    });
    root.querySelector('[data-duty-show-all]').addEventListener('change', event => {
        const form = event.target.form;
        const params = new URLSearchParams(new FormData(form));
        params.set('hydraulic', event.target.checked ? 'all' : form.querySelector('[type=hidden][name=hydraulic]').value);
        if (!form.querySelector('[name=q]').value || !form.querySelector('[name=h]').value) params.set('run', '0');
        location.assign(`${form.action}?${params}#duty-results`);
    });
    const find = name => root.querySelector(`[data-duty-${name}]`);
    const node = (tag, text, parent, attrs = {}) => {
        const el = document.createElement(tag); el.textContent = text;
        Object.entries(attrs).forEach(([key, value]) => el.setAttribute(key, value));
        parent.append(el); return el;
    };
    const svgNode = (tag, attrs, parent, text) => {
        const el = document.createElementNS('http://www.w3.org/2000/svg', tag);
        Object.entries(attrs).forEach(([key, value]) => el.setAttribute(key, value));
        if (text !== undefined) el.textContent = text;
        parent.append(el); return el;
    };
    const num = n => new Intl.NumberFormat('ru', { maximumFractionDigits: 3 }).format(n);
    const compactNum = n => new Intl.NumberFormat('ru', { maximumFractionDigits: 2 }).format(n);
    const colors = {blue:'#1f77b4',orange:'#ff7f0e',green:'#2ca02c',red:'#d62728',purple:'#9467bd',brown:'#8c564b',pink:'#e377c2',olive:'#bcbd22',cyan:'#17becf'};
    const choices = new Map();
    let activeId = null, renderedPlotWidth = 0;
    root.querySelector('.duty-reset').addEventListener('click', () => {
        if (activeId) memory?.clear(activeId.split('-')[0]);
    });
    const variantName = c => {
        const speed = /скорость\s*(\d+)/iu.exec(c.version || '');
        return speed ? `Скорость ${speed[1]}` : (c.version || 'Кривая').slice(0, 50);
    };
    const axisMax = value => {
        const raw = value / 5, scale = 10 ** Math.floor(Math.log10(raw || 1));
        return ([1, 2, 2.5, 5, 10].find(n => n * scale >= raw) || 10) * scale * 5;
    };
    function select(id, updateUrl = false) {
        const card = data.candidates.find(row => row.id === id || row.variants?.some(variant => variant.id === id)); if (!card) return;
        const variant = card.variants?.find(row => row.id === id);
        const c = variant ? {...card, ...variant} : card;
        activeId = id;
        const returnLink = root.querySelector('[data-duty-return]');
        if (returnLink) {
            returnLink.href = `${c.url}#product-purchase`;
            returnLink.hidden = false;
            returnLink.title = c.name;
        }
        if (updateUrl) root.dataset.dutyContext = 'model';
        const selectedInput = root.querySelector('[data-duty-selected]');
        if (selectedInput && updateUrl) {
            selectedInput.name = 'selected';
            selectedInput.value = c.id;
        }
        if (data.q !== null && data.h !== null) {
            let rememberedSelection = selectedInput?.name ? selectedInput.value : `${c.product_id}-none`;
            if (rememberedSelection !== `${c.product_id}-none` && !card.variants?.some(row => row.id === rememberedSelection)) {
                rememberedSelection = `${c.product_id}-none`;
            }
            memory?.save(c.product_id, {...checkedInput, hz: c.hz || checkedInput.hz,
                selected: rememberedSelection}, c);
        }
        choices.set(c.product_id, id);
        root.querySelectorAll('[data-duty-select]').forEach(button => button.setAttribute('aria-pressed', String(Number(button.closest('[data-product-id]').dataset.productId) === c.product_id)));
        find('name').textContent = c.name;
        find('variant').textContent = `${c.sku} · ${c.version || 'Материалы карточки товара'}${c.hz ? ` · ${c.hz} Гц` : (c.catalogue_graph ? ' · частота не подтверждена' : '')}${c.rpm ? ` · ${c.rpm} об/мин` : ''}${c.impeller ? ` · колесо ${c.impeller} мм` : ''}`;
        const speeds = find('speeds'); speeds.replaceChildren();
        if (card.variants?.length > 1) {
            [...card.variants].sort((a,b) => variantName(a).localeCompare(variantName(b),'ru',{numeric:true})).forEach(item => {
                const color = colors[item.curve_color] || '#243c4e';
                const button = node('button', variantName(item), speeds, {type:'button', 'aria-pressed':String(item.id === c.id), style:`--curve-color:${color}`, title:item.status_label});
                button.addEventListener('click', () => select(item.id, true));
            });
        }
        const plot = find('plot'); plot.replaceChildren();
        renderedPlotWidth = Math.round(plot.clientWidth);
        if (c.points.length > 1) {
            const width = mobile.matches ? Math.max(240, renderedPlotWidth) : 660;
            const height = mobile.matches ? 300 : 350;
            const left = mobile.matches ? 48 : 58, right = width - (mobile.matches ? 12 : 32), bottom = height - 56;
            const svg = svgNode('svg', { viewBox: `0 0 ${width} ${height}`, role: 'img', 'aria-label': `Кривая ${c.name}. Q — м³/ч, H — метры` }, plot);
            const family = (card.variants || [c]).flatMap(row => row.points);
            const maxQ = axisMax(Math.max(...family.map(p => p[0]), data.q || 0) * 1.04);
            const maxH = axisMax(Math.max(...family.map(p => p[1]), data.h || 0) * 1.08);
            const x = v => left + v / maxQ * (right - left), y = v => bottom - v / maxH * (bottom - 34);
            for (let i = 0; i <= 5; i++) {
                const xx = x(maxQ * i / 5), yy = y(maxH * i / 5);
                svgNode('line', { x1: xx, x2: xx, y1: 34, y2: bottom, stroke: '#e5e9ec' }, svg);
                svgNode('line', { x1: left, x2: right, y1: yy, y2: yy, stroke: '#e5e9ec' }, svg);
                svgNode('text', { x: xx, y: bottom + 22, 'text-anchor': 'middle', 'font-size': 12, fill: '#69737c' }, svg, num(maxQ * i / 5));
                svgNode('text', { x: left - 9, y: yy + 4, 'text-anchor': 'end', 'font-size': 12, fill: '#69737c' }, svg, num(maxH * i / 5));
            }
            svgNode('text', { x: left, y: 18, 'font-size': 13 }, svg, 'H, м');
            svgNode('text', { x: right, y: height - 7, 'text-anchor': 'end', 'font-size': 13 }, svg, 'Q, м³/ч');
            (card.variants || []).filter(row => row.id !== c.id && row.points.length > 1).forEach(row => {
                const background = svgNode('polyline', {points:row.points.map(p => `${x(p[0])},${y(p[1])}`).join(' '), stroke:colors[row.curve_color] || '#243c4e', 'stroke-width':1.5, opacity:.22, fill:'none'},svg);
                svgNode('title',{},background,variantName(row));
            });
            svgNode('polyline', { points: c.points.map(p => `${x(p[0])},${y(p[1])}`).join(' '), stroke: colors[c.curve_color] || '#243c4e', 'stroke-width': 3, fill: 'none' }, svg);
            if (data.q !== null && data.h !== null) {
                svgNode('path', { d: `M${left} ${y(data.h)}H${x(data.q)}V${bottom}`, stroke: '#fa414b', 'stroke-dasharray': '4 4', fill: 'none' }, svg);
                const dot = svgNode('circle', { cx: x(data.q), cy: y(data.h), r: 6, 'data-duty-point': '', fill: '#fa414b', stroke: 'white', 'stroke-width': 2 }, svg);
                svgNode('title', {}, dot, `Рабочая точка: ${num(data.q)} м³/ч; ${num(data.h)} м`);
                svgNode('text', { x: left + 4, y: y(data.h) - 8, fill: '#fa414b', 'font-size': 13, 'font-weight': 600 }, svg, num(data.h));
                svgNode('text', { x: x(data.q) + 7, y: bottom - 7, fill: '#fa414b', 'font-size': 13, 'font-weight': 600 }, svg, num(data.q));
            }
            node('p', '━ Кривая выбранного насоса · 🔴 Заданная рабочая точка', plot, { class: 'duty-hint' });
        } else if (c.catalog_materials?.graph) {
            const graph = c.catalog_materials.graph;
            const figure = node('figure', '', plot, { class: 'duty-catalog-graph' });
            const link = node('a', '', figure, { href: graph.url, target: '_blank', rel: 'noopener noreferrer', title: 'Открыть график в полном размере' });
            node('img', '', link, { src: graph.url, alt: `${graph.title}: ${c.name}` });
            node('figcaption', 'График из вкладки «Размеры и графики». Открыть в полном размере ↗', figure);
            node('p', c.graph_sync_status === 'review' ? 'График не удалось надёжно распознать автоматически. Требуется проверка шкал и кривых; старая кривая не используется.' : 'График ожидает фоновой обработки. После распознавания рабочая точка появится автоматически. Старая кривая не используется.', plot, { class: 'duty-hint' });
        } else node('p', 'Для этого артикула пока нет числовых данных Q–H для расчёта на выбранной частоте. Максимумы Q/H не подтверждают рабочую точку.', plot, { class: 'duty-empty' });
        find('result').textContent = c.head === null ? (c.status === 'outside' ? 'Рабочая точка вне диапазона. Соответствие не подтверждено.' : 'Гидравлическое соответствие не подтверждено.') : `H при Q ${c.uncertainty ? '≈' : '='} ${num(c.head)} м · запас ${c.margin >= 0 ? '+' : ''}${num(c.margin)} м · ${c.uncertain ? 'в пределах точности графика — требуется проверка' : (c.catalogue_graph ? (c.graph_status === 'passes' ? 'по изображению есть запас — исполнение сверить' : 'по изображению напора недостаточно') : (c.status === 'passes' ? 'по гидравлике проходит' : 'напора недостаточно'))}${c.uncertainty ? ` · точность чтения ±${num(c.uncertainty)} м` : ''}`;
        find('result').classList.toggle('is-warning', c.excess || c.uncertain);
        if (c.excess) find('result').textContent += ' · Слишком большой запас: проверьте регулирование или выберите меньший насос.';
        if (c.boundary) find('result').textContent += ' · Точка у границы проверенной кривой.';
        const selectedCard = root.querySelector(`[data-product-id="${c.product_id}"]`);
        const fit = selectedCard.querySelector('[data-card-fit]');
        fit.textContent = c.excess ? 'Большой запас' : (c.uncertain ? 'Проверить точку' : (c.boundary ? 'У границы кривой' : ((c.status === 'passes' || c.graph_status === 'passes') ? (c.catalogue_graph ? 'По графику' : 'По паспорту') : (c.status === 'insufficient' ? 'Не хватает H' : (c.status === 'outside' ? 'Вне кривой' : 'Нет данных Q–H')))));
        fit.title = c.status_label;
        fit.classList.toggle('is-warning', c.excess || c.uncertain || c.boundary || ['insufficient','outside'].includes(c.status));
        fit.classList.toggle('is-muted', c.head === null && c.status === 'unknown');
        selectedCard.querySelector('[data-card-version]').textContent = /скорость\s*\d/iu.test(c.version || '') ? ` · ${variantName(c)}` : '';
        selectedCard.querySelector('[data-card-metrics]').textContent = c.head === null ? '' : `H ${compactNum(c.head)} м · запас ${c.margin >= 0 ? '+' : ''}${compactNum(c.margin)} м`;
        const docs = find('docs'); docs.replaceChildren();
        node('strong', c.sku, docs);
        if (c.source) {
            node('p', `${c.source.synthetic ? 'ДЕМО — синтетические данные' : 'Источник кривой'} · ${c.source.page}`, docs);
            if (c.source.catalogue) node('p', c.source.note, docs, {class: 'duty-hint'});
            if (c.source.digitization) {
                node('p', `Оцифровано по графику · артикул производителя ${c.source.digitization.manufacturer_article} · точность чтения ±${num(c.uncertainty)} м. Это точность чтения, не допуск насоса.`, docs, { class: 'duty-hint' });
                const method = node('details', '', docs);
                node('summary', 'Как прочитан график', method);
                node('p', c.source.digitization.note, method, { class: 'duty-hint' });
            }
            const revision = node('details', '', docs);
            node('summary', 'Ревизия источника', revision);
            node('small', c.source.revision, revision, { style: 'overflow-wrap:anywhere' });
            if (/^https:\/\//.test(c.source.url)) node('a', c.source.catalogue ? 'Исходный график ↗' : 'Источник производителя ↗', docs, { href: c.source.url, target: '_blank', rel: 'noopener noreferrer' });
        }
        c.documents.forEach(doc => node('a', `PDF · ${doc.title} ↗`, docs, { href: doc.url, target: '_blank', rel: 'noopener noreferrer' }));
        const materials = c.catalog_materials || { drawings: [], documents: [] };
        const verifiedUrls = new Set(c.documents.map(doc => doc.url));
        const catalogDocuments = materials.documents.filter(doc => !verifiedUrls.has(doc.url));
        if (catalogDocuments.length || materials.drawings.length) {
            node('h3', 'Из карточки товара', docs);
            node('p', 'Уже загруженные материалы. Проверьте применимость к выбранному исполнению и частоте.', docs, { class: 'duty-hint' });
            catalogDocuments.forEach(doc => node('a', `${doc.title} ↗`, docs, { href: doc.url, target: '_blank', rel: 'noopener noreferrer' }));
            materials.drawings.forEach(drawing => {
                const link = node('a', '', docs, { href: drawing.url, target: '_blank', rel: 'noopener noreferrer', class: 'duty-drawing-link' });
                const icon = svgNode('svg', { viewBox: '0 0 24 24', width: '24', height: '24', fill: 'none', stroke: 'currentColor', 'stroke-width': '1.6', 'stroke-linecap': 'round', 'stroke-linejoin': 'round', 'aria-hidden': 'true', class: 'duty-drawing-icon' }, link);
                if (drawing.is_graph) {
                    svgNode('path', { d: 'M4 3v17h17M7 6c5 0 8 3 12 10' }, icon);
                    svgNode('path', { d: 'M8 18v2m6-2v2M4 8h2m-2 6h2' }, icon);
                } else {
                    svgNode('rect', { x: '7', y: '7', width: '10', height: '10', rx: '1' }, icon);
                    svgNode('path', { d: 'M7 3h10M7 2v2m10-2v2M3 7v10M2 7h2m-2 10h2M10 10h4v4h-4z' }, icon);
                }
                node('span', `${drawing.title} ↗`, link);
            });
            node('a', 'Открыть карточку товара ↗', docs, { href: c.url, target: '_blank', rel: 'noopener noreferrer' });
        }
        if (!c.documents.length && !materials.documents.length && !materials.drawings.length) node('p', 'Документы и графики в карточке этого товара пока не загружены.', docs);
        if (c.source && data.q !== null && data.h !== null) node('a', 'Лист расчёта · сохранить PDF', docs, { href: `/tools/pump-selector/report?${new URLSearchParams({ selected: c.id, q: data.q, h: data.h, tip: root.querySelector('[name=tip]').value, hz: c.hz || root.querySelector('[name=hz]').value })}`, target: '_blank', rel: 'noopener' });
        node('p', c.source?.catalogue ? 'Изображение привязано к этой карточке; применимость к частоте и исполнению проверяется по паспорту.' : 'Числовая кривая проверяется отдельно для артикула, исполнения и частоты.', docs, { class: 'duty-hint' });
        if (updateUrl) {
            const url = new URL(location.href); url.searchParams.set('selected', id); history.replaceState(null, '', url);
            if (matchMedia('(max-width: 700px)').matches) find('name').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }
    root.querySelectorAll('[data-duty-select]').forEach(button => button.addEventListener('click', () => select(choices.get(Number(button.closest('[data-product-id]').dataset.productId)) || button.dataset.dutySelect, true)));
    root.querySelectorAll('[name=mode]').forEach(radio => radio.addEventListener('change', () => { find('method').hidden = radio.value !== 'calculate'; }));
    select(data.selected);
    if (typeof ResizeObserver !== 'undefined') {
        new ResizeObserver(() => {
            if (activeId && Math.round(find('plot').clientWidth) !== renderedPlotWidth) select(activeId);
        }).observe(find('plot'));
    }
    if (mobile.matches && location.hash === '#duty-chart') {
        (root.querySelector('[role=alert]') || root.querySelector(data.selected ? '#duty-chart' : '#duty-results')).scrollIntoView({block: 'start'});
    }
})();
