const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const app = fs.readFileSync('public/assets/js/app.js', 'utf8');
const start = app.indexOf('function initRequestStatus()');
const end = app.indexOf('/** Формы с классом js-autoform', start);
assert.ok(start >= 0 && end > start);

const statuses = {
    prompt: {hidden: true},
    'telegram-test': {hidden: true},
    'telegram-digest': {hidden: true},
};
const buttons = Object.keys(statuses).map((key) => ({
    dataset: {waitButton: key},
    attributes: {},
    setAttribute(name, value) { this.attributes[name] = value; },
    removeAttribute(name) { delete this.attributes[name]; },
}));
const form = {
    querySelector(selector) {
        const key = selector.match(/^\[data-wait-status="(.+)"\]$/)?.[1];
        return statuses[key];
    },
    querySelectorAll(selector) {
        return selector === '[data-wait-status]' ? Object.values(statuses) : buttons;
    },
    addEventListener(name, callback) { this[name] = callback; },
};
const document = {querySelector: () => form};
const window = {addEventListener(name, callback) { this[name] = callback; }};
vm.runInNewContext(app.slice(start, end) + '\ninitRequestStatus();', {document, window});

form.submit({submitter: {dataset: {}}, defaultPrevented: false});
assert.ok(Object.values(statuses).every((status) => status.hidden));
for (const button of buttons) {
    const status = statuses[button.dataset.waitButton];
    form.submit({submitter: button, defaultPrevented: true});
    assert.equal(status.hidden, true);
    form.submit({submitter: button, defaultPrevented: false});
    assert.equal(status.hidden, false);
    assert.equal(button.attributes['aria-disabled'], 'true');
    let prevented = false;
    form.submit({submitter: button, preventDefault() { prevented = true; }});
    assert.equal(prevented, true);
    window.pageshow();
    assert.equal(status.hidden, true);
    assert.equal(button.attributes['aria-disabled'], undefined);
}
console.log('Ожидание ответа ИИ и отправки в Telegram проверено.');
