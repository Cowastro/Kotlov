(() => {
    const root = document.querySelector('[data-duty-selector]');
    if (!root) return;
    const data = JSON.parse(document.getElementById('duty-data').textContent);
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
    const axisMax = value => {
        const raw = value / 5, scale = 10 ** Math.floor(Math.log10(raw || 1));
        return ([1, 2, 2.5, 5, 10].find(n => n * scale >= raw) || 10) * scale * 5;
    };
    function select(id, updateUrl = false) {
        const c = data.candidates.find(row => row.id === id); if (!c) return;
        root.querySelectorAll('[data-duty-select]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.dutySelect === id)));
        find('name').textContent = c.name;
        find('variant').textContent = `${c.sku} · ${c.version || 'Материалы карточки товара'}${c.hz ? ` · ${c.hz} Гц` : (c.catalogue_graph ? ' · частота не подтверждена' : '')}${c.rpm ? ` · ${c.rpm} об/мин` : ''}${c.impeller ? ` · колесо ${c.impeller} мм` : ''}`;
        const plot = find('plot'); plot.replaceChildren();
        if (c.points.length > 1) {
            const svg = svgNode('svg', { viewBox: '0 0 660 350', role: 'img', 'aria-label': `Кривая ${c.name}. Q — м³/ч, H — метры` }, plot);
            const maxQ = axisMax(Math.max(...c.points.map(p => p[0]), data.q || 0) * 1.04);
            const maxH = axisMax(Math.max(...c.points.map(p => p[1]), data.h || 0) * 1.08);
            const x = v => 58 + v / maxQ * 570, y = v => 294 - v / maxH * 260;
            for (let i = 0; i <= 5; i++) {
                const xx = x(maxQ * i / 5), yy = y(maxH * i / 5);
                svgNode('line', { x1: xx, x2: xx, y1: 34, y2: 294, stroke: '#e5e9ec' }, svg);
                svgNode('line', { x1: 58, x2: 628, y1: yy, y2: yy, stroke: '#e5e9ec' }, svg);
                svgNode('text', { x: xx, y: 316, 'text-anchor': 'middle', 'font-size': 12, fill: '#69737c' }, svg, num(maxQ * i / 5));
                svgNode('text', { x: 49, y: yy + 4, 'text-anchor': 'end', 'font-size': 12, fill: '#69737c' }, svg, num(maxH * i / 5));
            }
            svgNode('text', { x: 58, y: 18, 'font-size': 13 }, svg, 'H, м');
            svgNode('text', { x: 628, y: 343, 'text-anchor': 'end', 'font-size': 13 }, svg, 'Q, м³/ч');
            svgNode('polyline', { points: c.points.map(p => `${x(p[0])},${y(p[1])}`).join(' '), stroke: ({blue:'#1f77b4',orange:'#ff7f0e',green:'#2ca02c',red:'#d62728',purple:'#9467bd',brown:'#8c564b',pink:'#e377c2',olive:'#bcbd22',cyan:'#17becf'}[c.curve_color] || '#243c4e'), 'stroke-width': 3, fill: 'none' }, svg);
            if (data.q !== null && data.h !== null) {
                svgNode('path', { d: `M58 ${y(data.h)}H${x(data.q)}V294`, stroke: '#fa414b', 'stroke-dasharray': '4 4', fill: 'none' }, svg);
                const dot = svgNode('circle', { cx: x(data.q), cy: y(data.h), r: 6, 'data-duty-point': '', fill: '#fa414b', stroke: 'white', 'stroke-width': 2 }, svg);
                svgNode('title', {}, dot, `Рабочая точка: ${num(data.q)} м³/ч; ${num(data.h)} м`);
                svgNode('text', { x: 62, y: y(data.h) - 8, fill: '#fa414b', 'font-size': 13, 'font-weight': 600 }, svg, num(data.h));
                svgNode('text', { x: x(data.q) + 7, y: 287, fill: '#fa414b', 'font-size': 13, 'font-weight': 600 }, svg, num(data.q));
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
                node('img', '', link, { src: drawing.url, alt: drawing.title, loading: 'lazy', width: '48', height: '48' });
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
    root.querySelectorAll('[data-duty-select]').forEach(button => button.addEventListener('click', () => select(button.dataset.dutySelect, true)));
    root.querySelectorAll('[name=mode]').forEach(radio => radio.addEventListener('change', () => { find('method').hidden = radio.value !== 'calculate'; }));
    select(data.selected);
})();
