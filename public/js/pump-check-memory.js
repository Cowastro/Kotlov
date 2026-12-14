(function (root, createMemory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = createMemory;
    } else {
        let storage;
        try { storage = root.localStorage; } catch (_) { /* Browsing can continue without storage. */ }
        root.PumpCheckMemory = createMemory(storage, root.location.origin);
    }
})(typeof window === 'undefined' ? null : window, function createMemory(storage, origin) {
    const prefix = 'kotlov:pump-check:v1:';
    const types = ['circulation', 'multistage', 'monoblock', 'borehole', 'drainage', 'stations', 'surface', 'sewage'];
    const validId = id => /^[1-9]\d*$/.test(String(id)) && Number.isSafeInteger(Number(id));
    function normalize(id, input) {
        if (!validId(id) || !input || typeof input !== 'object') return null;
        if (!['number', 'string'].includes(typeof input.q) || !['number', 'string'].includes(typeof input.h)) return null;
        const q = Number(input.q), h = Number(input.h);
        const params = {
            tip: input.tip, q: String(q), h: String(h),
            qunit: input.qunit || 'm3h', hunit: input.hunit || 'm',
            hz: String(input.hz || 50), mode: input.mode || 'direct',
            selected: input.selected || `${id}-none`
        };
        if (!types.includes(params.tip) || !Number.isFinite(q) || q <= 0 || q > 100000
            || !Number.isFinite(h) || h <= 0 || h > 10000
            || !['m3h', 'lmin'].includes(params.qunit) || !['m', 'bar'].includes(params.hunit)
            || !['50', '60'].includes(params.hz) || !['direct', 'calculate'].includes(params.mode)
            || !new RegExp(`^${id}-(?:none|\\d+|g\\d+-\\d+)$`).test(params.selected)) return null;
        return params;
    }
    function outcome(id, result) {
        if (!result || !new RegExp(`^${id}-(?:none|\\d+|g\\d+-\\d+)$`).test(result.id)) return null;
        const evidence = /^[a-f0-9]{64}$/.test(result.evidence_key || '') ? result.evidence_key : null;
        const passes = result.status === 'passes' || result.graph_status === 'passes';
        const state = !evidence ? 'unknown' : result.uncertain === true ? 'uncertain'
            : passes ? (result.excess === true ? 'excess' : result.boundary === true ? 'boundary' : 'passes')
                : result.status === 'insufficient' ? 'insufficient' : result.status === 'outside' ? 'outside' : 'unknown';
        return {selection: result.id, evidence, state,
            margin: typeof result.margin === 'number' && Number.isFinite(result.margin) ? result.margin : null};
    }
    const pointKey = params => JSON.stringify([params.q, params.h, params.qunit, params.hunit, params.hz]);
    function read(id, href) {
        if (!validId(id)) return null;
        try {
            const record = JSON.parse(storage.getItem(prefix + id));
            if (record?.version !== 1 || record.productId !== String(id)) return null;
            const params = normalize(id, record.params);
            const url = new URL(href, origin);
            if (!params || url.origin !== origin || url.pathname !== '/tools/pump-selector'
                || url.searchParams.get('tip') !== params.tip) return null;
            return {record, params, url};
        } catch (_) { return null; }
    }
    return {
        save(id, input, result = null) {
            const params = normalize(id, input);
            if (!params) return false;
            const last = outcome(id, result);
            if (last) last.point = pointKey(params);
            try {
                storage.setItem(prefix + id, JSON.stringify({version: 1, productId: String(id), params, outcome: last}));
                return true;
            } catch (_) { return false; }
        },
        restore(id, href) {
            const saved = read(id, href);
            if (saved) {
                const {params, url} = saved;
                Object.entries(params).forEach(([name, value]) => url.searchParams.set(name, value));
                url.searchParams.set('hydraulic', 'all');
                url.searchParams.set('run', '1');
                url.hash = 'duty-chart';
                return url.href;
            }
            return null;
        },
        summary(id, href, evidence = {}, speeds = {}) {
            const saved = read(id, href);
            if (!saved) return null;
            const {params, record} = saved;
            evidence = evidence && typeof evidence === 'object' ? evidence : {};
            const labels = {passes: 'Напора хватает', insufficient: 'Не хватает напора', outside: 'Точка вне графика',
                uncertain: 'Нужно уточнить', excess: 'Хватает · большой запас', boundary: 'Хватает · край графика',
                unknown: 'Не подтверждено', stale: 'Проверить заново'};
            const result = record.outcome;
            let state = 'stale';
            if (result && result.point === pointKey(params) && Object.hasOwn(labels, result.state)
                && (params.selected === `${id}-none` || params.selected === result.selection)) {
                if (!result.evidence && result.state === 'unknown') state = 'unknown';
                else if (/^[a-f0-9]{64}$/.test(result.evidence || '') && evidence[`${result.selection}:${params.hz}`] === result.evidence) state = result.state;
            }
            const format = value => new Intl.NumberFormat('ru', {maximumSignificantDigits: 10}).format(Number(value));
            const point = `${format(params.q)} ${params.qunit === 'lmin' ? 'л/мин' : 'м³/ч'} · ${format(params.h)} ${params.hunit === 'bar' ? 'бар' : 'м'}`;
            const speed = state !== 'stale' && result?.evidence && speeds && typeof speeds === 'object'
                ? speeds[`${result.selection}:${params.hz}`] : null;
            let label = labels[state];
            const margin = result?.margin;
            if (typeof margin === 'number' && Number.isFinite(margin)) {
                const amount = new Intl.NumberFormat('ru', Math.abs(margin) > 0 && Math.abs(margin) < 0.1
                    ? {maximumSignificantDigits: 2} : {maximumFractionDigits: 1}).format(Math.abs(margin));
                const signed = `${margin > 0 ? '+' : margin < 0 ? '−' : ''}${amount} м`;
                if (state === 'passes' && margin >= 0) label = `Хватает · запас ${signed}`;
                else if (state === 'insufficient' && margin < 0) label = `Не хватает ${amount} м`;
                else if (state === 'uncertain') label = `Уточнить · разница ${signed}`;
                else if (state === 'excess' && margin >= 0) label = `Большой запас ${signed}`;
                else if (state === 'boundary' && margin >= 0) label = `Край графика · запас ${signed}`;
            }
            return {point, state, label, speed: typeof speed === 'string' ? speed : null};
        },
        clear(id) {
            if (!validId(id)) return;
            try { storage.removeItem(prefix + id); } catch (_) { /* Optional browser storage. */ }
        }
    };
});
