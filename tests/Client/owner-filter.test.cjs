const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const app = fs.readFileSync('public/assets/js/app.js', 'utf8');
const start = app.indexOf('function initAutoForms()');
const end = app.indexOf('/** Переключение светлой', start);
assert.ok(start >= 0 && end > start);
const storage = new Map();

function page(admin, search = '', options = ['', 'first', 'second'], blocked = false) {
    const owner = {
        value: new URLSearchParams(search).get('owner') || '',
        options: options.map((value) => ({value})),
        addEventListener(name, callback) { this[name] = callback; },
    };
    const form = {
        dataset: {ownerFilter: admin},
        submitted: 0,
        querySelector() { return owner; },
        querySelectorAll() { return [owner]; },
        submit() { this.submitted++; },
    };
    const localStorage = {
        getItem(key) { if (blocked) throw new Error('blocked'); return storage.get(key) ?? null; },
        setItem(key, value) { if (blocked) throw new Error('blocked'); storage.set(key, value); },
    };
    const document = {querySelectorAll() { return [form]; }};
    vm.runInNewContext(app.slice(start, end) + '\ninitAutoForms();', {
        document, localStorage, window: {location: {search}}, URLSearchParams,
    });
    return {owner, form};
}

const first = page('admin');
first.owner.value = 'first';
first.owner.change();
assert.equal(first.form.submitted, 1);
const restored = page('admin');
assert.equal(restored.owner.value, 'first');
assert.equal(restored.form.submitted, 1);
assert.equal(page('other-admin').form.submitted, 0);
assert.equal(page('admin', '', ['', 'second']).form.submitted, 0);
const reset = page('admin', '?owner=first');
reset.owner.value = '';
reset.owner.change();
assert.equal(page('admin').form.submitted, 0);
assert.equal(page('admin', '?owner=second').owner.value, 'second');
assert.equal(page('admin').owner.value, 'second');
const unavailable = page('admin', '', ['', 'first', 'second'], true);
unavailable.owner.change();
assert.equal(unavailable.form.submitted, 1);
console.log('Сохранение фильтра владельца проверено.');
