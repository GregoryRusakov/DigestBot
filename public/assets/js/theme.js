// Применяем сохранённую тему до отрисовки страницы.
(function () {
    let saved = null;
    try {
        saved = localStorage.getItem('theme');
    } catch (e) {
        // Если хранилище недоступно, используем настройку системы.
    }

    const systemDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
    const dark = saved === 'dark' || (saved !== 'light' && systemDark);
    document.documentElement.dataset.theme = dark ? 'dark' : 'light';
})();
