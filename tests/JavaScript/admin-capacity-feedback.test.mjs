import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../../resources/js/admin-capacity-feedback.js', import.meta.url), 'utf8');
function fixture(ready = true) {
    const events = [], registrations = [], listeners = [];
    const livewire = { interceptRequest(callback) { registrations.push(callback); } };
    const window = { dispatchEvent(event) { events.push(event.type); } };
    if (ready) window.Livewire = livewire;
    const context = vm.createContext({ window, document: { addEventListener(name, callback, options) { listeners.push({name, callback, options}); } }, CustomEvent: class { constructor(type) { this.type = type; } } });
    vm.runInContext(source, context);
    return { events, registrations, listeners, window, livewire, context };
}
test('only admission-control 503 is handled, with no replay or reload', () => {
    const f = fixture();
    let handle;
    f.registrations[0]({ onError(callback) { handle = callback; } });
    let prevented = 0;
    const invoke = (status, marker) => handle({ response: { status, headers: new Headers(marker ? {'X-Kotlov-Capacity': marker} : {}) }, preventDefault() { prevented++; } });
    invoke(503, 'busy');
    assert.equal(prevented, 1);
    assert.deepEqual(f.events, ['kotlov-capacity-busy']);
    for (const [status, marker] of [[503, null], [500, 'busy'], [419, null], [403, null]]) invoke(status, marker);
    assert.equal(prevented, 1);
    assert.equal(f.events.length, 1);
    vm.runInContext(source, f.context);
    assert.equal(f.registrations.length, 1);
});
test('registers once when Livewire starts after the panel hook', () => {
    const f = fixture(false);
    assert.equal(f.listeners[0].name, 'livewire:init');
    assert.equal(f.listeners[0].options.once, true);
    f.window.Livewire = f.livewire;
    f.listeners[0].callback();
    assert.equal(f.registrations.length, 1);
});
