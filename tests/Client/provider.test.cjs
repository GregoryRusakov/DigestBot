const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const app = fs.readFileSync('public/assets/js/app.js', 'utf8');
const start = app.indexOf('function initProviderFields()');
const end = app.indexOf('/** Показывает настройки прокси', start);
assert.ok(start >= 0 && end > start);

const control = (dataset = {}) => ({
    dataset,
    value: '',
    disabled: false,
    hasAttribute(name) { return name === 'data-admin-only' && this.adminOnly === true; },
    addEventListener(name, callback) { this[name] = callback; },
});
const select = control();
select.value = 'gigachat';
const gigaInput = control();
const openInput = control();
const restrictedInput = control();
restrictedInput.adminOnly = true;
const groups = [
    {dataset: {providerFields: 'gigachat'}, querySelectorAll: () => [gigaInput]},
    {dataset: {providerFields: 'openai'}, querySelectorAll: () => [openInput, restrictedInput]},
];
const links = [control({providerPreset: 'openai'}), control({providerPreset: 'deepseek'})];
const url = control();
const model = control();
const document = {
    querySelector(selector) {
        return {'[data-provider-type]': select, '[name="openai_api_url"]': url, '[name="openai_model"]': model}[selector];
    },
    querySelectorAll(selector) {
        return {'[data-provider-fields]': groups, '[data-provider-preset]': links}[selector];
    },
};
vm.runInNewContext(app.slice(start, end) + '\ninitProviderFields();', {document});
assert.equal(groups[0].hidden, false);
assert.equal(openInput.disabled, true);
select.value = 'openai';
select.change();
assert.equal(groups[0].hidden, true);
assert.equal(gigaInput.disabled, true);
assert.equal(openInput.disabled, false);
assert.equal(restrictedInput.disabled, true);
links[0].click({preventDefault() {}});
assert.equal(url.value, 'https://api.openai.com/v1/chat/completions');
assert.equal(model.value, 'gpt-4o-mini');
links[1].click({preventDefault() {}});
assert.equal(url.value, 'https://api.deepseek.com/v1/chat/completions');
assert.equal(model.value, 'deepseek-chat');
console.log('Поля и настройки провайдеров проверены.');
