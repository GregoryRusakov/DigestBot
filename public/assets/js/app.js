// DigestBot: клиентские скрипты. Сборщик не используется — нативные ES-модули.

const pad = (value) => String(value).padStart(2, '0');

/** Показывает, сколько осталось до ближайшего запуска. */
function initRelativeTimes() {
    const nodes = document.querySelectorAll('.js-relative[data-timestamp]');
    if (nodes.length === 0) {
        return;
    }

    const tick = () => {
        const now = Date.now();

        nodes.forEach((node) => {
            const target = Number(node.dataset.timestamp) * 1000;
            if (!Number.isFinite(target) || target <= 0) {
                return;
            }

            const diff = Math.round((target - now) / 1000);
            if (diff <= 0) {
                node.textContent = 'вот-вот';
                return;
            }

            const hours = Math.floor(diff / 3600);
            const minutes = Math.floor((diff % 3600) / 60);
            node.textContent = `через ${pad(hours)}:${pad(minutes)}`;
        });
    };

    tick();
    window.setInterval(tick, 30000);
}

document.addEventListener('DOMContentLoaded', () => {
    initRelativeTimes();
    initTabs();
    initRequestStatus();
    initMenu();
    initTheme();
    initAutoForms();
    initScheduleHint();
    initNumericInputs();
    initTelegramCredentialHint();
    initTelegramProxyFields();
    initAnswerDirectoryHint();
    initModelSelect();
    initProviderFields();
    initPromptVariables();
    initPromptExample();
    initShortPromptExample();
});

/** Не допускает букв и знаков в числовых полях карточки бота. */
function initNumericInputs() {
    document.querySelectorAll('input[data-numeric]').forEach((input) => {
        const allowed = input.dataset.numeric === 'decimal' ? /^[0-9.,]+$/ : /^[0-9]+$/;

        input.addEventListener('beforeinput', (event) => {
            if (event.data && !allowed.test(event.data)) {
                event.preventDefault();
            }
        });

        input.addEventListener('paste', (event) => {
            const text = event.clipboardData?.getData('text') ?? '';
            if (!allowed.test(text)) {
                event.preventDefault();
            }
        });

        input.addEventListener('keydown', (event) => {
            if (['e', 'E', '+', '-'].includes(event.key)
                || (input.dataset.numeric === 'integer' && ['.', ','].includes(event.key))) {
                event.preventDefault();
            }
        });

        if (input.hasAttribute('data-limit-range')) {
            const isValid = () => !input.validity.badInput && (input.value === ''
                || (/^[0-9]+$/.test(input.value)
                    && Number(input.value) >= Number(input.min)
                    && Number(input.value) <= Number(input.max)));
            let previousValue = isValid() ? input.value : '';

            input.addEventListener('input', () => {
                if (!isValid()) {
                    input.value = previousValue;
                    return;
                }

                previousValue = input.value;
            });
        }
    });
}

/** Показывает поля выбранного провайдера и подставляет стандартные настройки. */
function initProviderFields() {
    const select = document.querySelector('[data-provider-type]');
    if (!select) return;

    const paint = () => document.querySelectorAll('[data-provider-fields]').forEach((fields) => {
        fields.hidden = fields.dataset.providerFields !== select.value;
        fields.querySelectorAll('input, select').forEach((input) => { input.disabled = fields.hidden || input.hasAttribute('data-admin-only'); });
    });
    select.addEventListener('change', paint);
    paint();

    const presets = {
        openai: {url: 'https://api.openai.com/v1/chat/completions', model: 'gpt-4o-mini'},
        deepseek: {url: 'https://api.deepseek.com/v1/chat/completions', model: 'deepseek-chat'},
    };
    document.querySelectorAll('[data-provider-preset]').forEach((link) => {
        link.addEventListener('click', (event) => {
            event.preventDefault();
            const preset = presets[link.dataset.providerPreset];
            if (!preset) return;
            document.querySelector('[name="openai_api_url"]').value = preset.url;
            document.querySelector('[name="openai_model"]').value = preset.model;
        });
    });
}

/** Показывает настройки прокси только при включённом VPN. */
function initTelegramProxyFields() {
    const toggle = document.querySelector('[data-telegram-proxy-toggle]');
    const fields = document.querySelector('[data-telegram-proxy-fields]');
    if (!toggle || !fields) {
        return;
    }

    const paint = () => { fields.hidden = !toggle.checked; };
    toggle.addEventListener('change', paint);
    paint();
}

/** Показывает каталог ответов на вкладке Telegram. */
function initAnswerDirectoryHint() {
    const input = document.querySelector('[name="answer_dir"]');
    const info = document.querySelector('[data-answer-dir-info]');
    const value = document.querySelector('[data-answer-dir-value]');
    const warning = document.querySelector('[data-answer-dir-warning]');

    if (!input || !info || !value || !warning) {
        return;
    }

    const paint = () => {
        const path = input.value.trim();
        value.textContent = path;
        info.hidden = path === '';
        warning.hidden = path !== '';
    };

    input.addEventListener('input', paint);
    paint();
}

/** Подставляет ссылку на выбранного Telegram-бота в подсказку о chat_id. */
function initTelegramCredentialHint() {
    const select = document.querySelector('[data-telegram-credential]');
    const name = document.querySelector('[data-telegram-name]');

    if (!select || !name) {
        return;
    }

    const paint = () => {
        name.textContent = '';
        if (!select.value) {
            return;
        }

        const username = (select.selectedOptions[0].dataset.botUsername || '').replace(/^@/, '');
        if (!/^[A-Za-z0-9_]{5,32}$/.test(username)) {
            name.textContent = ' (укажите username бота в настройках подключения)';
            return;
        }

        const link = document.createElement('a');
        link.href = `https://t.me/${username}`;
        link.textContent = username;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        name.append(' (бот ', link, ')');
    };

    select.addEventListener('change', paint);
    paint();
}

/** Заготовка промпта: сравнение двух свежих отчётов. */
const PROMPT_EXAMPLE = [
    'Ниже два отчёта, каждый начинается строкой «=== Файл: имя ===».',
    'Первый файл — самый свежий, второй — предыдущий по времени.',
    '',
    'Сравни их и ответь строго по пунктам:',
    '1. Что изменилось (список).',
    '2. Что появилось нового и что исчезло.',
    '3. Какие числа выросли, какие упали — с цифрами.',
    '4. Итог: три строки, самое важное.',
    '',
    'Файлы:',
    '{{files.list}}',
    '',
    'Если отчёт всего один или различий нет — честно напиши об этом, не выдумывай.',
    '',
    'Данные:',
    '{{files.content}}',
].join('\n');

/** Краткий пример сравнения нового и предыдущего файла. */
const SHORT_PROMPT_EXAMPLE = [
    'Сравни два файла ниже. Первый файл — новый, второй — предыдущий.',
    '',
    'Напиши понятное человеку сообщение о том, что изменилось в новом файле.',
    '',
    'Начни с короткого итога в одном-двух предложениях. Затем расскажи:',
    '• Что появилось нового.',
    '• Что изменилось — приведи прежние и новые значения, если они есть.',
    '• Что исчезло или больше не упоминается.',
    '',
    'Пиши простым языком, без технических подробностей и повторов.',
    'Упоминай только изменения, которые можно подтвердить по файлам.',
    'Если различий нет, так и напиши. Если файл только один, сообщи,',
    'что сравнение невозможно.',
    '',
    'Файлы:',
    '',
    '{{files.content}}',
].join('\n');

/** Подставляет краткий пример, сохраняя системный промпт. */
function initShortPromptExample() {
    const trigger = document.getElementById('prompt-example-short');
    const textarea = document.getElementById('prompt-template');
    if (!trigger || !textarea) {
        return;
    }

    trigger.addEventListener('click', () => {
        if (textarea.value.trim() !== '' && !window.confirm('Промпт-шаблон уже заполнен. Заменить его кратким примером?')) {
            return;
        }

        textarea.value = SHORT_PROMPT_EXAMPLE;
        textarea.focus();
        textarea.setSelectionRange(textarea.value.length, textarea.value.length);
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
    });
}

/** Заготовка системного промпта к примеру выше. */
const SYSTEM_EXAMPLE = [
    'Ты — аналитик отчётности.',
    'Сравниваешь документы, находишь изменения и объясняешь их кратко, по делу, без домыслов.',
    'Пишешь по-русски, простыми словами, цифры приводишь точно.',
].join(' ');

/** «Пример промпта»: подставляет заготовки, спрашивая о замене, если поля заняты. */
function initPromptExample() {
    const trigger = document.getElementById('prompt-example');
    const textarea = document.getElementById('prompt-template');
    const system = document.getElementById('system-prompt');

    if (!trigger || !textarea) {
        return;
    }

    trigger.addEventListener('click', () => {
        const filled = [];

        if (textarea.value.trim() !== '') {
            filled.push('промпт-шаблон');
        }

        if (system && system.value.trim() !== '') {
            filled.push('системный промпт');
        }

        if (filled.length > 0) {
            const replace = window.confirm(
                'Уже заполнено: ' + filled.join(', ') + '.\n\n'
                + 'Заменить примером? Нажмите «Отмена», чтобы оставить как есть.',
            );

            if (!replace) {
                return;
            }
        }

        textarea.value = PROMPT_EXAMPLE;
        textarea.focus();
        textarea.setSelectionRange(textarea.value.length, textarea.value.length);
        textarea.dispatchEvent(new Event('input', { bubbles: true }));

        if (system) {
            system.value = SYSTEM_EXAMPLE;
            system.dispatchEvent(new Event('input', { bubbles: true }));
        }
    });
}

/** Переменные промпта: нажатие вставляет их туда, где стоит курсор. */
function initPromptVariables() {
    const textarea = document.getElementById('prompt-template');
    const chips = document.querySelectorAll('.var-chip[data-var]');

    if (!textarea || chips.length === 0) {
        return;
    }

    chips.forEach((chip) => {
        chip.addEventListener('click', () => {
            const variable = chip.dataset.var || '';
            const start = typeof textarea.selectionStart === 'number'
                ? textarea.selectionStart
                : textarea.value.length;
            const end = typeof textarea.selectionEnd === 'number' ? textarea.selectionEnd : start;

            textarea.value = textarea.value.slice(0, start) + variable + textarea.value.slice(end);

            const caret = start + variable.length;
            textarea.focus();
            textarea.setSelectionRange(caret, caret);
            textarea.dispatchEvent(new Event('input', { bubbles: true }));
        });
    });
}

/** Список моделей GigaChat: пункт «Прочее» открывает поле для своего идентификатора. */
function initModelSelect() {
    const select = document.querySelector('[data-model-select]');
    const custom = document.querySelector('[data-model-custom]');

    if (!select || !custom) {
        return;
    }

    const paint = () => {
        custom.hidden = select.value !== '__custom__';
    };

    select.addEventListener('change', () => {
        paint();

        if (!custom.hidden) {
            const input = custom.querySelector('input');
            if (input) {
                input.focus();
            }
        }
    });

    paint();
}

/** Подсказка под полем «Режим»: показывает описание выбранного варианта. */
function initScheduleHint() {
    const select = document.querySelector('[data-schedule-mode]');
    if (!select) {
        return;
    }

    const hints = document.querySelectorAll('[data-schedule-hint]');
    if (hints.length === 0) {
        return;
    }

    const interval = document.querySelector('[name="interval_minutes"]');
    const cronInfo = document.querySelector('[data-schedule-cron-info]');
    if (interval) {
        interval.addEventListener('change', () => {
            if (interval.value !== '' && Number(interval.value) < 5) {
                interval.value = '5';
            }
        });
    }

    const paint = () => {
        hints.forEach((hint) => {
            hint.hidden = hint.dataset.scheduleHint !== select.value;
        });
        document.querySelectorAll('[data-schedule-field]').forEach((field) => {
            field.hidden = field.dataset.scheduleField !== select.value;
        });
        if (cronInfo) {
            cronInfo.hidden = select.value === 'manual';
        }
        if (interval) {
            interval.disabled = select.value !== 'interval';
            if (!interval.disabled && interval.value.trim() === '') {
                interval.value = '5';
            }
        }
    };

    select.addEventListener('change', paint);
    paint();
}

/** Показывает ожидание ответа ИИ или отправки в Telegram. */
function initRequestStatus() {
    const form = document.querySelector('form.bot-form');
    if (!form) {
        return;
    }

    let pending = false;
    form.addEventListener('submit', (event) => {
        if (pending) {
            event.preventDefault();
            return;
        }
        const button = event.submitter;
        const key = button?.dataset.waitButton;
        if (event.defaultPrevented || !key) {
            return;
        }
        const status = form.querySelector(`[data-wait-status="${key}"]`);
        if (!status) {
            return;
        }

        pending = true;
        status.hidden = false;
        button.setAttribute('aria-disabled', 'true');
    });

    window.addEventListener('pageshow', () => {
        pending = false;
        form.querySelectorAll('[data-wait-status]').forEach((status) => { status.hidden = true; });
        form.querySelectorAll('[data-wait-button]').forEach((button) => { button.removeAttribute('aria-disabled'); });
    });
}

/** Формы с классом js-autoform отправляются сразу после смены фильтра. */
function initAutoForms() {
    document.querySelectorAll('form.js-autoform').forEach((form) => {
        const owner = form.dataset.ownerFilter ? form.querySelector('select[name="owner"]') : null;
        const storageKey = owner ? `bot-owner-filter:${form.dataset.ownerFilter}` : null;

        if (owner) {
            try {
                const params = new URLSearchParams(window.location.search);
                if (params.has('owner')) {
                    if (Array.from(owner.options).some((option) => option.value === params.get('owner'))) {
                        localStorage.setItem(storageKey, owner.value);
                    }
                } else {
                    const saved = localStorage.getItem(storageKey);
                    if (saved && Array.from(owner.options).some((option) => option.value === saved)) {
                        owner.value = saved;
                        form.submit();
                    }
                }
            } catch (e) {
                // Если хранилище недоступно, фильтр работает без сохранения.
            }
        }

        form.querySelectorAll('select, input[type="date"]').forEach((field) => {
            field.addEventListener('change', () => {
                if (field === owner) {
                    try {
                        localStorage.setItem(storageKey, owner.value);
                    } catch (e) {
                        // Фильтр остаётся доступен без сохранения.
                    }
                }
                form.submit();
            });
        });
    });
}

/** Переключение светлой и тёмной темы сегментами «Светлая / Тёмная». */
function initTheme() {
    const options = document.querySelectorAll('.theme-switch-option');
    if (options.length === 0) {
        return;
    }

    const paint = () => {
        const dark = document.documentElement.dataset.theme === 'dark';

        options.forEach((option) => {
            const isActive = (option.dataset.themeValue === 'dark') === dark;
            option.classList.toggle('is-active', isActive);
            option.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        });
    };

    options.forEach((option) => {
        option.addEventListener('click', () => {
            const next = option.dataset.themeValue === 'dark' ? 'dark' : 'light';
            document.documentElement.dataset.theme = next;

            try {
                localStorage.setItem('theme', next);
            } catch (e) {
                // Приватный режим — просто не запоминаем выбор.
            }

            paint();
        });
    });

    paint();
}

/** Меню-шторка на телефоне и планшете. */
function initMenu() {
    const toggle = document.getElementById('menu-toggle');
    const overlay = document.getElementById('menu-overlay');

    if (!toggle) {
        return;
    }

    const close = () => document.body.classList.remove('menu-open');

    toggle.addEventListener('click', () => {
        document.body.classList.toggle('menu-open');
    });

    if (overlay) {
        overlay.addEventListener('click', close);
    }

    document.querySelectorAll('.side-link').forEach((link) => {
        link.addEventListener('click', close);
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            close();
        }
    });
}

/** Переключение вкладок в карточке бота. */
function initTabs() {
    const tabs = document.querySelectorAll('.tab[data-tab]');
    if (tabs.length === 0) {
        return;
    }

    const activate = (name) => {
        document.querySelectorAll('.tab[data-tab]').forEach((item) => {
            item.classList.toggle('is-active', item.dataset.tab === name);
        });

        document.querySelectorAll('.tab-panel[data-panel]').forEach((panel) => {
            panel.classList.toggle('is-active', panel.dataset.panel === name);
        });

        // Запоминаем вкладку в форме: после сохранения вернёмся на неё же.
        const activeTabField = document.getElementById('bot-active-tab');
        if (activeTabField) {
            activeTabField.value = name;
        }

        // Кнопки, привязанные к одной вкладке (например, «Выполнить сейчас»).
        document.querySelectorAll('[data-tab-only]').forEach((element) => {
            element.hidden = element.dataset.tabOnly !== name;
        });
        document.querySelectorAll('[data-hide-on-tab]').forEach((element) => {
            element.hidden = element.dataset.hideOnTab === name;
        });
    };

    tabs.forEach((tab) => {
        tab.addEventListener('click', () => activate(tab.dataset.tab));
    });

    const form = document.querySelector('form[data-active-tab]');
    if (form && form.dataset.activeTab) {
        activate(form.dataset.activeTab);
    }

    // Ссылки вида /bots/{id}#schedule открывают нужную вкладку.
    const hash = window.location.hash.replace('#', '');
    if (hash) {
        const target = document.querySelector(`.tab[data-tab="${hash}"]`);
        if (target) {
            activate(hash);
        }
    }

    window.addEventListener('hashchange', () => {
        const next = window.location.hash.replace('#', '');
        if (next && document.querySelector(`.tab[data-tab="${next}"]`)) {
            activate(next);
        }
    });
}
