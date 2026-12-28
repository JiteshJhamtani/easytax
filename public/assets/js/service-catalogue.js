(() => {
    const form = document.getElementById('service-search');
    const results = document.getElementById('service-results');
    const error = document.getElementById('service-error');
    const shortcuts = document.querySelector('.catalogue-shortcuts');
    const {q, type, fee, sort} = form.elements;
    let timer;
    let request;

    function syncFee() {
        fee.disabled = type.value === 'quote';
        if (fee.disabled) fee.value = '';
    }

    function searchUrl() {
        const url = new URL(form.action);
        for (const [key, value] of new FormData(form)) {
            if (value.trim()) url.searchParams.set(key, value.trim());
        }
        return url;
    }

    function update(url, mode, delay = 0) {
        clearTimeout(timer);
        request?.abort();
        const controller = new AbortController();
        request = controller;
        error.hidden = true;
        results.setAttribute('aria-busy', 'true');

        timer = setTimeout(async () => {
            try {
                const response = await fetch(url, {
                    headers: {'X-Service-Results': '1', 'X-Requested-With': 'XMLHttpRequest'},
                    signal: controller.signal,
                });
                if (!response.ok || response.redirected) throw new Error('Unexpected response');
                const template = document.createElement('template');
                template.innerHTML = await response.text();
                if (controller.signal.aborted) return;
                const page = template.content.firstElementChild;
                if (!page?.matches('[data-service-page]')) throw new Error('Missing results');

                results.replaceChildren(page);
                document.getElementById('service-status').textContent = page.querySelector('#service-count').textContent;
                if (mode === 'page') {
                    history.pushState(null, '', url);
                    results.focus({preventScroll: true});
                    results.scrollIntoView({block: 'start'});
                } else if (mode === 'filter') {
                    history.replaceState(null, '', url);
                }
            } catch (exception) {
                if (controller.signal.aborted) return;
                error.querySelector('a').href = url;
                error.hidden = false;
            } finally {
                if (!controller.signal.aborted) results.setAttribute('aria-busy', 'false');
            }
        }, delay);
    }

    function filter() {
        syncFee();
        update(searchUrl(), 'filter');
    }

    syncFee();
    form.addEventListener('submit', event => {
        event.preventDefault();
        filter();
    });
    q.addEventListener('input', event => {
        if (!event.isComposing) update(searchUrl(), 'filter', 180);
    });
    q.addEventListener('compositionend', () => update(searchUrl(), 'filter', 180));
    form.addEventListener('change', event => {
        if (event.target !== q) filter();
    });
    sort.addEventListener('change', filter);
    document.addEventListener('keydown', event => {
        if (event.isComposing || event.ctrlKey || event.altKey || event.metaKey) return;
        if (event.key === 'Escape') {
            if (shortcuts) shortcuts.open = false;
            if (event.target === q && q.value) {
                q.value = '';
                filter();
            }
        }
        if (event.key === '/' && !event.target.matches('input, select, textarea, [contenteditable]')) {
            event.preventDefault();
            if (shortcuts) shortcuts.open = false;
            q.focus();
            q.select();
        }
    });
    document.addEventListener('click', event => {
        if (shortcuts && !shortcuts.contains(event.target)) shortcuts.open = false;
    });
    results.addEventListener('click', event => {
        const link = event.target.closest('.catalogue-pages a');
        if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (results.getAttribute('aria-busy') === 'false') update(new URL(link.href), 'page');
    });
    window.addEventListener('popstate', () => {
        const url = new URL(location.href);
        for (const key of ['q', 'category', 'type', 'fee', 'sort']) {
            form.elements[key].value = url.searchParams.get(key) || '';
        }
        syncFee();
        update(url, 'back');
    });
})();
