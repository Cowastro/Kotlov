const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const vm = require('node:vm');
const bridge = {exports: {}};
vm.runInNewContext(readFileSync(join(__dirname, '../../public/js/pump-check-memory.js'), 'utf8'), {module: bridge, URL});
const createMemory = bridge.exports;

const origin = 'https://kotlov.by';
const href = id => `${origin}/tools/pump-selector?tip=circulation&selected=${id}-none&hz=50&run=0`;
const params = {tip: 'circulation', q: '100', h: '0.3', qunit: 'lmin', hunit: 'bar', hz: '60', selected: '42-g89-1'};
function fixture() {
    const records = new Map();
    const storage = {getItem: key => records.get(key) ?? null, setItem: (key, value) => records.set(key, value), removeItem: key => records.delete(key)};
    return {records, storage, memory: createMemory(storage, origin)};
}

test('reopening a pump restores the raw duty point, units, frequency and chosen speed', () => {
    const {storage, memory} = fixture();
    assert.equal(memory.save(42, params), true);
    const url = new URL(createMemory(storage, origin).restore(42, href(42)));
    for (const [key, value] of Object.entries(params)) assert.equal(url.searchParams.get(key), value);
    assert.equal(url.searchParams.get('run'), '1');
    assert.equal(url.searchParams.get('hydraulic'), 'all');
    assert.equal(url.hash, '#duty-chart');
});

test('each pump retains its own point and reset only clears that pump', () => {
    const {memory} = fixture();
    memory.save(42, params);
    assert.equal(memory.restore(43, href(43)), null);
    memory.save(43, {...params, q: '6', selected: '43-none'});
    assert.equal(new URL(memory.restore(42, href(42))).searchParams.get('q'), '100');
    assert.equal(new URL(memory.restore(43, href(43))).searchParams.get('q'), '6');
    memory.clear(42);
    assert.equal(memory.restore(42, href(42)), null);
    assert.notEqual(memory.restore(43, href(43)), null);
});

test('incomplete or invalid edits cannot overwrite the last checked point', () => {
    const {memory} = fixture();
    memory.save(42, params);
    for (const invalid of [{q: ''}, {h: -1}, {q: Infinity}, {q: true}, {q: 100001}, {h: 10001}, {hz: 55}, {qunit: 'gpm'}, {selected: '43-1'}]) {
        assert.equal(memory.save(42, {...params, ...invalid}), false);
    }
    assert.equal(new URL(memory.restore(42, href(42))).searchParams.get('q'), '100');
});

test('corrupt records, wrong product IDs and old versions are ignored', () => {
    const {memory, records} = fixture();
    for (const value of ['not-json', 'null', JSON.stringify({version: 0}), JSON.stringify({version: 1, productId: '43', params})]) {
        records.set('kotlov:pump-check:v1:42', value);
        assert.equal(memory.restore(42, href(42)), null);
    }
});

test('a repurposed pump type or external destination cannot inherit a stored check', () => {
    const {memory} = fixture();
    memory.save(42, {...params, return_url: 'https://evil.example', price: 1});
    assert.equal(memory.restore(42, href(42).replace('tip=circulation', 'tip=borehole')), null);
    assert.equal(memory.restore(42, href(42).replace(origin, 'https://evil.example')), null);
    assert.equal(memory.restore(42, `${origin}/admin/orders`), null);
    const url = new URL(memory.restore(42, href(42)));
    assert.equal(url.searchParams.has('return_url'), false);
    assert.equal(url.searchParams.has('price'), false);
});

test('blocked storage and quota failures do not break ordinary checking', () => {
    const storage = {getItem() { throw new Error('blocked'); }, setItem() { throw new Error('quota'); }, removeItem() { throw new Error('blocked'); }};
    const memory = createMemory(storage, origin);
    assert.equal(memory.save(42, params), false);
    assert.equal(memory.restore(42, href(42)), null);
    assert.doesNotThrow(() => memory.clear(42));
    assert.equal(createMemory(undefined, origin).restore(42, href(42)), null);
});

test('a card already open picks up the latest check on click and after reset', () => {
    const {memory} = fixture();
    const events = {}, pageEvents = {};
    const link = {href: href(42), addEventListener: (event, handler) => { events[event] = handler; }};
    const panel = {dataset: {productId: '42'}, querySelector: selector => selector === '.pump-check__action' ? link : null};
    vm.runInNewContext(readFileSync(join(__dirname, '../../public/js/pump-product-memory.js'), 'utf8'), {
        window: {PumpCheckMemory: memory, addEventListener: (event, handler) => { pageEvents[event] = handler; }},
        document: {querySelector: () => panel}
    });
    assert.equal(link.href, href(42));
    memory.save(42, params);
    events.click();
    assert.equal(new URL(link.href).searchParams.get('q'), '100');
    memory.save(42, {...params, q: '120'});
    pageEvents.pageshow();
    assert.equal(new URL(link.href).searchParams.get('q'), '120');
    memory.clear(42);
    events.click();
    assert.equal(link.href, href(42));
});

const evidenceKey = 'a'.repeat(64);
const currentEvidence = {'42-g89-1:60': evidenceKey};
const result = {id: '42-g89-1', evidence_key: evidenceKey, status: 'unknown', graph_status: 'passes'};

test('compact summary uses original units and a current graph verdict', () => {
    const {memory} = fixture();
    memory.save(42, params, result);
    const summary = memory.summary(42, href(42), currentEvidence);
    assert.equal(summary.point, '100 л/мин · 0,3 бар');
    assert.equal(summary.state, 'passes');
    assert.equal(summary.label, 'Напора хватает');
    assert.equal(memory.summary(43, href(43), currentEvidence), null);
});

test('insufficient, outside, uncertain and excessive head remain distinct', () => {
    const {memory} = fixture();
    for (const [changes, state] of [
        [{status: 'insufficient', graph_status: 'insufficient'}, 'insufficient'],
        [{status: 'outside', graph_status: 'outside'}, 'outside'],
        [{uncertain: true}, 'uncertain'],
        [{excess: true}, 'excess'],
        [{boundary: true}, 'boundary'],
        [{evidence_key: null}, 'unknown']
    ]) {
        memory.save(42, params, {...result, ...changes});
        assert.equal(memory.summary(42, href(42), currentEvidence).state, state);
    }
});

test('head surplus and shortage are shown in metres, with honest uncertainty and no stale amount', () => {
    const {memory} = fixture();
    for (const [changes, label] of [
        [{margin: 0.716}, 'Хватает · запас +0,7 м'],
        [{margin: -2.842, status: 'insufficient', graph_status: 'insufficient'}, 'Не хватает 2,8 м'],
        [{margin: 0}, 'Хватает · запас 0 м'],
        [{margin: 0.016, uncertain: true}, 'Уточнить · разница +0,016 м'],
        [{margin: -0.024, uncertain: true}, 'Уточнить · разница −0,024 м'],
        [{margin: 59.88, excess: true}, 'Большой запас +59,9 м'],
        [{margin: 0.716, boundary: true}, 'Край графика · запас +0,7 м'],
        [{margin: 0.716, status: 'outside', graph_status: 'outside'}, 'Точка вне графика'],
        [{margin: 0.716, evidence_key: null}, 'Не подтверждено'],
        [{margin: '0.716'}, 'Напора хватает'],
        [{margin: Infinity}, 'Напора хватает'],
        [{margin: -1}, 'Напора хватает']
    ]) {
        memory.save(42, params, {...result, ...changes});
        assert.equal(memory.summary(42, href(42), currentEvidence).label, label);
        assert.equal(memory.summary(42, href(42), {}).label, changes.evidence_key === null ? 'Не подтверждено' : 'Проверить заново');
    }
});

test('changed curves, missing evidence and a different frequency cannot show old success', () => {
    const {memory} = fixture();
    memory.save(42, params, result);
    for (const evidence of [{}, null, {'42-g89-1:60': 'b'.repeat(64)}, {'42-g89-1:50': evidenceKey}]) {
        assert.equal(memory.summary(42, href(42), evidence).state, 'stale');
    }
    memory.save(42, params, {...result, evidence_key: 'b'.repeat(64)});
    assert.equal(memory.summary(42, href(42), {'42-g89-1:60': 'b'.repeat(64)}).state, 'passes');
});

test('legacy saved points keep their parameters without inventing a verdict', () => {
    const {memory} = fixture();
    memory.save(42, params);
    assert.equal(memory.summary(42, href(42), currentEvidence).state, 'stale');
    assert.equal(new URL(memory.restore(42, href(42))).searchParams.get('q'), '100');
    memory.save(42, params, {...result, id: '43-g89-1'});
    assert.equal(memory.summary(42, href(42), currentEvidence).state, 'stale');
});

test('the last check uses only the speed of its current matching curve', () => {
    const {memory} = fixture();
    const speeds = {'42-g89-1:60': 'Скорость 2', '42-g89-2:60': 'Скорость 3', '42-g89-1:50': 'Скорость 1'};
    memory.save(42, params, result);
    assert.equal(memory.summary(42, href(42), currentEvidence, speeds).speed, 'Скорость 2');
    assert.equal(memory.summary(42, href(42), {}, speeds).speed, null);
    assert.equal(memory.summary(42, href(42), currentEvidence, {}).speed, null);
    assert.equal(memory.summary(42, href(42), currentEvidence, null).speed, null);
    memory.save(42, {...params, selected: '42-none'}, result);
    assert.equal(memory.summary(42, href(42), currentEvidence, speeds).speed, 'Скорость 2');
    memory.save(42, {...params, selected: '42-g89-2'}, {...result, id: '42-g89-2'});
    assert.equal(memory.summary(42, href(42), {'42-g89-2:60': evidenceKey}, speeds).speed, 'Скорость 3');
});

test('a different point or speed cannot inherit the previous positive verdict', () => {
    const {memory, records} = fixture();
    memory.save(42, params, result);
    const key = 'kotlov:pump-check:v1:42';
    const original = JSON.parse(records.get(key));
    for (const change of [{h: '10'}, {hunit: 'm'}, {selected: '42-g89-2'}]) {
        records.set(key, JSON.stringify({...original, params: {...original.params, ...change}}));
        assert.equal(memory.summary(42, href(42), currentEvidence).state, 'stale');
    }
});

test('the card displays the compact verdict and removes it after reset', () => {
    const {memory} = fixture();
    memory.save(42, params, {...result, margin: 0.716});
    const events = {}, point = {}, status = {dataset: {}};
    const box = {hidden: true, querySelector: selector => selector === '[data-pump-last-point]' ? point : status};
    const link = {href: href(42), addEventListener() {}};
    const panel = {dataset: {productId: '42'}, querySelector: selector => ({
        '.pump-check__action': link, '[data-pump-last-result]': box,
        '[data-pump-evidence]': {textContent: JSON.stringify(currentEvidence)},
        '[data-pump-speeds]': {textContent: JSON.stringify({'42-g89-1:60': 'Скорость 2'})}
    })[selector] || null};
    vm.runInNewContext(readFileSync(join(__dirname, '../../public/js/pump-product-memory.js'), 'utf8'), {
        window: {PumpCheckMemory: memory, addEventListener: (event, handler) => { events[event] = handler; }},
        document: {querySelector: () => panel}
    });
    assert.equal(box.hidden, false);
    assert.equal(point.textContent, '100 л/мин · 0,3 бар · ск. 2');
    assert.match(box.title, /Скорость 2/);
    assert.equal(status.textContent, 'Хватает · запас +0,7 м');
    assert.equal(status.dataset.state, 'passes');
    memory.clear(42);
    events.pageshow();
    assert.equal(box.hidden, true);
    assert.equal(panel.dataset.hasLastResult, undefined);
});
