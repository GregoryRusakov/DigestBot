const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const app = fs.readFileSync('public/assets/js/app.js', 'utf8');
const start = app.indexOf('function initTelegramCredentialHint()');
const end = app.indexOf('/** Заготовка промпта', start);
assert.ok(start >= 0 && end > start);

function element() {
    return {
        textContent: '', children: [],
        append(...children) { this.children.push(...children); },
        replaceChildren(...children) { this.children = children; },
        cloneNode() { return Object.assign(element(), this); },
    };
}
const select = {
    value: 'first', selectedOptions: [{dataset: {botUsername: '@first_bot'}}],
    addEventListener(event, callback) { this[event] = callback; },
};
const name = element();
const recipient = element();
const document = {
    querySelector(selector) {
        return {'[data-telegram-credential]': select, '[data-telegram-name]': name,
            '[data-telegram-recipient-bot]': recipient}[selector];
    },
    createElement() { return element(); },
};
vm.runInNewContext(app.slice(start, end) + '\ninitTelegramCredentialHint();', {document});
assert.equal(recipient.children[0].href, 'https://t.me/first_bot');
assert.equal(recipient.children[0].textContent, 't.me/first_bot');
select.selectedOptions[0].dataset.botUsername = 'second_bot';
select.change();
assert.equal(recipient.children[0].href, 'https://t.me/second_bot');
select.selectedOptions[0].dataset.botUsername = 'invalid/name';
select.change();
assert.equal(recipient.textContent, 'выбранного бота');
assert.match(name.textContent, /укажите username/);
console.log('Ссылка на выбранного Telegram-бота проверена.');
