const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const app = fs.readFileSync('public/assets/js/app.js', 'utf8');
const start = app.indexOf('function initAutoForms()');
const end = app.indexOf('/** Переключение светлой', start);
assert.ok(start >= 0 && end > start);
const storage = new Map();
const template = fs.readFileSync('templates/bots/index.twig', 'utf8');
const migration = template.match(/<script>([\s\S]*?)<\/script>/)?.[1];
assert.ok(migration);

function page(admin, migrate = true, options = ['', 'first', 'second'], blocked = false) {
    const owner = {
        value: '',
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
    const classes = new Set();
    const document = {
        querySelectorAll() { return [form]; },
        querySelector() { return migrate ? form : null; },
        documentElement: {classList: {add(value) { classes.add(value); }, remove(value) { classes.delete(value); }}},
    };
    const window = {
        location: {reload() { this.reloaded = true; }},
        addEventListener(name, callback) { this[name] = callback; },
    };
    vm.runInNewContext(migration, {document, localStorage});
    vm.runInNewContext(app.slice(start, end) + '\ninitAutoForms();', {
        document, window,
    });
    return {owner, form, classes, window};
}

storage.set('bot-owner-filter:admin', 'first');
const restored = page('admin');
assert.equal(restored.owner.value, 'first');
assert.equal(restored.form.submitted, 1);
assert.equal(restored.classes.has('owner-filter-migrating'), true);
assert.equal(page('other-admin').form.submitted, 0);
assert.equal(page('admin', true, ['', 'second']).form.submitted, 0);
assert.equal(page('admin', false).form.submitted, 0);
const unavailable = page('admin', true, ['', 'first', 'second'], true);
unavailable.owner.change();
assert.equal(unavailable.form.submitted, 1);
assert.equal(unavailable.classes.has('owner-filter-migrating'), true);
const history = page('admin', false);
history.window.pagehide();
assert.equal(history.classes.has('owner-filter-migrating'), true);
history.window.pageshow({persisted: true});
assert.equal(history.window.location.reloaded, true);
console.log('Перенос сохранённого фильтра владельца проверен.');
