const form = document.querySelector('[data-live-search]');
const input = form.elements.q;
const results = document.querySelector('[data-search-results]');
const status = document.querySelector('[data-search-status]');
let timer;
let request;

function showStatus(message, visible = false) {
    status.classList.toggle('visually-hidden', !visible);
    status.textContent = message;
}

function cancelSearch() {
    clearTimeout(timer);
    request?.abort();
    results.removeAttribute('aria-busy');
    showStatus('');
}

async function updateResults(url) {
    const current = new AbortController();
    request = current;
    results.setAttribute('aria-busy', 'true');
    showStatus('Поиск статей…');

    try {
        const response = await fetch(url, { signal: current.signal, cache: 'no-store', redirect: 'error' });
        if (!response.ok) {
            throw new Error('Search request failed.');
        }

        const html = await response.text();
        if (current.signal.aborted) {
            return;
        }

        const page = new DOMParser().parseFromString(html, 'text/html');
        const nextResults = page.querySelector('[data-search-results]');
        const count = nextResults?.querySelector('[data-search-count]')?.dataset.searchCount;
        if (count === undefined) {
            throw new Error('Search results are missing.');
        }

        history.replaceState(history.state, '', url);
        results.replaceChildren(...nextResults.childNodes);
        input.removeAttribute('aria-invalid');
        input.removeAttribute('aria-describedby');
        showStatus(`Статей в выдаче — ${count}.`);
    } catch {
        if (!current.signal.aborted) {
            showStatus('Не удалось обновить выдачу. Нажмите «Найти», чтобы повторить поиск.', true);
        }
    } finally {
        if (request === current) {
            results.removeAttribute('aria-busy');
        }
    }
}

function scheduleSearch(event) {
    cancelSearch();
    if (event.isComposing || !input.validity.valid) {
        return;
    }

    const url = new URL(form.action);
    url.search = new URLSearchParams(new FormData(form));
    const query = input.value.trim();
    if (query === '') {
        url.searchParams.delete('q');
    } else {
        url.searchParams.set('q', query);
    }

    timer = setTimeout(() => updateResults(url), 250);
}

input.addEventListener('input', scheduleSearch);
input.addEventListener('compositionstart', cancelSearch);
input.addEventListener('compositionend', scheduleSearch);
form.addEventListener('submit', cancelSearch);
window.addEventListener('pagehide', cancelSearch);
