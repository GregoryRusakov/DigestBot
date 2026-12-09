const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const bootstrap = fs.readFileSync('public/assets/js/theme.js', 'utf8');
const app = fs.readFileSync('public/assets/js/app.js', 'utf8');
const start = app.indexOf('function initTheme()');
const end = app.indexOf('/** Меню-шторка', start);
assert.ok(start >= 0 && end > start);
const themeControls = app.slice(start, end);
const storage = new Map();

function page(systemDark = false) {
    const buttons = ['light', 'dark'].map((value) => ({
        dataset: {themeValue: value},
        classList: {toggle() {}},
        setAttribute() {},
        addEventListener(name, callback) { this[name] = callback; },
    }));
    const document = {
        documentElement: {dataset: {}},
        querySelectorAll() { return buttons; },
    };
    const localStorage = {
        getItem(key) { return storage.get(key) ?? null; },
        setItem(key, value) { storage.set(key, value); },
    };
    const window = {matchMedia() { return {matches: systemDark}; }};
    const context = vm.createContext({document, localStorage, window});
    vm.runInContext(bootstrap, context);
    vm.runInContext(themeControls + '\ninitTheme();', context);
    return {document, buttons};
}

const first = page();
assert.equal(first.document.documentElement.dataset.theme, 'light');
first.buttons[1].click();
assert.equal(first.document.documentElement.dataset.theme, 'dark');
const nextPage = page();
assert.equal(nextPage.document.documentElement.dataset.theme, 'dark');
nextPage.buttons[0].click();
assert.equal(page(true).document.documentElement.dataset.theme, 'light');
storage.clear();
assert.equal(page(true).document.documentElement.dataset.theme, 'dark');
console.log('Переключение и сохранение темы проверены.');
