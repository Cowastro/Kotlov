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
    return {
        save(id, input) {
            const params = normalize(id, input);
            if (!params) return false;
            try {
                storage.setItem(prefix + id, JSON.stringify({version: 1, productId: String(id), params}));
                return true;
            } catch (_) { return false; }
        },
        restore(id, href) {
            if (!validId(id)) return null;
            try {
                const record = JSON.parse(storage.getItem(prefix + id));
                if (record?.version !== 1 || record.productId !== String(id)) return null;
                const params = normalize(id, record.params);
                const url = new URL(href, origin);
                if (!params || url.origin !== origin || url.pathname !== '/tools/pump-selector'
                    || url.searchParams.get('tip') !== params.tip) return null;
                Object.entries(params).forEach(([name, value]) => url.searchParams.set(name, value));
                url.searchParams.set('hydraulic', 'all');
                url.searchParams.set('run', '1');
                url.hash = 'duty-chart';
                return url.href;
            } catch (_) { return null; }
        },
        clear(id) {
            if (!validId(id)) return;
            try { storage.removeItem(prefix + id); } catch (_) { /* Optional browser storage. */ }
        }
    };
});
