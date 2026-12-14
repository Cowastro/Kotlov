import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
const source = readFileSync(new URL('../../resources/js/admin-background-polling.js', import.meta.url), 'utf8');
function fixture(ready = true) {
    let interceptor;
    let registrations = 0;
    const listeners = [];
    const livewire = { interceptAction(callback) { interceptor = callback; registrations++; } };
    const window = ready ? { Livewire: livewire } : {};
    const document = { visibilityState: 'visible', addEventListener(name, callback, options) { listeners.push({name, callback, options}); } };
    const context = vm.createContext({ window, document });
    vm.runInContext(source, context);
    return { window, document, context, listeners, livewire, call(action) { interceptor({action}); }, registrations() { return registrations; } };
}
test('only scheduled polls are cancelled in hidden tabs; manual actions always pass', () => {
    const f = fixture();
    let cancelled = 0;
    const action = { name: 'pollInbox', metadata: { type: 'poll' }, cancel() { cancelled++; } };
    f.call(action);
    assert.equal(cancelled, 0);
    f.document.visibilityState = 'hidden';
    f.call(action);
    assert.equal(cancelled, 1);
    for (const metadata of [{}, {type:'click'}, {type:'submit'}, {type:'model.live'}]) f.call({...action, metadata});
    f.call({ ...action, metadata: undefined });
    assert.equal(cancelled, 1);
    // Visibility restores normal polling without re-running mount/resetting cursors.
    f.document.visibilityState = 'visible';
    f.call(action);
    assert.equal(cancelled, 1);
    vm.runInContext(source, f.context);
    assert.equal(f.registrations(), 1);
});
test('initially hidden tabs and late Livewire initialization are handled', () => {
    const f = fixture(false);
    f.document.visibilityState = 'hidden';
    f.window.Livewire = f.livewire;
    assert.equal(f.listeners[0].name, 'livewire:init');
    assert.equal(f.listeners[0].options.once, true);
    f.listeners[0].callback();
    let cancelled = false;
    f.call({metadata:{type:'poll'}, cancel() { cancelled = true; }});
    assert.equal(cancelled, true);
});
