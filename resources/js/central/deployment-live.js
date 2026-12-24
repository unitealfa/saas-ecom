let active = null;

function unmount() {
    active?.stop();
    active = null;
}

function mount() {
    unmount();
    const root = document.querySelector('[data-deployment-live]');
    if (!root) return;

    const status = root.querySelector('[data-live-status]');
    const parts = [...root.querySelectorAll('[data-live-part]')];
    const applied = new Map();
    let timer = null;
    let request = null;
    let stopped = false;
    let failures = 0;

    const message = text => {
        if (status && status.textContent !== text) status.textContent = text;
    };
    const schedule = delay => {
        clearTimeout(timer);
        if (!stopped && !document.hidden) timer = setTimeout(poll, delay);
    };
    const busy = part => part.contains(document.activeElement)
        || !!part.querySelector('dialog[open], [aria-expanded="true"]');

    async function poll() {
        if (stopped || document.hidden || request || !root.isConnected) return;
        const controller = new AbortController();
        request = controller;
        const timeout = setTimeout(() => controller.abort(), 10000);
        try {
            const url = new URL(root.dataset.liveUrl, window.location.href);
            if (url.origin !== window.location.origin) throw new Error('origin');
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller.signal,
            });
            if (response.redirected || [401, 403, 419].includes(response.status)) {
                stopped = true;
                message('Accès expiré ou retiré. Rechargez la page pour continuer.');
                return;
            }
            if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) {
                throw new Error('response');
            }
            const data = await response.json();
            if (stopped || controller.signal.aborted || !root.isConnected) return;
            let paused = false;
            for (const part of parts) {
                const html = data[part.dataset.livePart];
                if (typeof html !== 'string') continue;
                const version = data.versions?.[part.dataset.livePart];
                if (typeof version !== 'string' || applied.get(part) === version) continue;
                if (busy(part)) {
                    paused = true;
                    continue;
                }
                part.innerHTML = html;
                applied.set(part, version);
            }
            failures = 0;
            message(paused
                ? 'Actualisation en pause pendant votre interaction.'
                : 'Actualisation automatique toutes les 5 secondes.');
        } catch {
            if (!stopped && !document.hidden && root.isConnected) {
                failures++;
                message('Connexion interrompue. Nouvelle tentative automatique.');
            }
        } finally {
            clearTimeout(timeout);
            if (request === controller) request = null;
            if (!stopped && root.isConnected) schedule(failures ? Math.min(30000, 5000 * 2 ** failures) : 5000);
        }
    }

    function visibility() {
        clearTimeout(timer);
        if (document.hidden) request?.abort();
        else schedule(0);
    }
    function focusOut() {
        if (!document.hidden) schedule(500);
    }
    document.addEventListener('visibilitychange', visibility);
    root.addEventListener('focusout', focusOut);
    active = { stop() {
        stopped = true;
        clearTimeout(timer);
        request?.abort();
        document.removeEventListener('visibilitychange', visibility);
        root.removeEventListener('focusout', focusOut);
    }};
    schedule(5000);
}

document.addEventListener('DOMContentLoaded', mount);
document.addEventListener('livewire:navigated', mount);
document.addEventListener('livewire:navigating', unmount);
window.addEventListener('pagehide', unmount);
window.addEventListener('pageshow', mount);
