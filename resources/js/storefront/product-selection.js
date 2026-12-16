const root = document.querySelector('[data-order-preparation]');
if (root) {
    const data = JSON.parse(root.dataset.productSelection);
    const lines = root.querySelector('[data-order-lines]');
    const total = root.querySelector('[data-order-total]');
    const add = root.querySelector('[data-add-line]');
    const first = lines.firstElementChild;
    const template = first.cloneNode(true);
    const states = new Map();
    let serial = 0;
    const gallery = document.querySelector('[data-product-gallery]');
    const money = value => `${value} ${data.currency}`;
    const decimal = value => typeof value === 'string' && /^\d+\.\d{2}$/.test(value);
    const summary = document.querySelector('[data-product-price-summary]');
    const cents = value => BigInt(value.replace('.', ''));
    const validPromotion = quote => {
        const saving = cents(quote.base_price) - cents(quote.price);
        const promo = quote.promotion;
        if (saving < 0n) return false;
        if (saving === 0n) return promo === null;
        return !!promo && typeof promo.label === 'string' && decimal(promo.discount_amount)
            && cents(promo.discount_amount) === saving
            && (promo.discount_percentage === null || (decimal(promo.discount_percentage) && cents(promo.discount_percentage) <= 10000n));
    };
    function renderPrice(block, quote) {
        if (!block) return;
        const promo = quote?.promotion ?? null;
        const old = block.querySelector('[data-old-price]');
        const box = block.querySelector('[data-promotion-box]');
        block.querySelector('[data-price]').textContent = quote ? money(quote.price) : '—';
        old.hidden = !promo;
        old.textContent = promo ? money(quote.base_price) : '';
        box.hidden = !promo;
        const percent = promo?.discount_percentage;
        block.querySelector('[data-promotion-badge]').textContent = percent != null
            ? `-${percent.replace(/0+$/, '').replace(/\.$/, '')} %` : 'Promotion';
        block.querySelector('[data-promotion-label]').textContent = promo?.label ?? '';
        block.querySelector('[data-promotion-saving]').textContent = promo
            ? `Économisez ${money(promo.discount_amount)} par unité` : '';
    }
    function recalculate() {
        add.disabled = states.size >= data.max_lines;
        let number = 0;
        for (const [line] of states) {
            const remove = line.querySelector('[data-remove-line]');
            remove.hidden = states.size === 1;
            remove.disabled = states.size === 1;
            const title = line.querySelector('[data-line-title]');
            title.textContent = states.size === 1 ? 'Choix du produit' : `Sélection ${++number}`;
        }
        root.querySelector('[data-order-total-row]').hidden = states.size === 1;
        if ([...states.values()].some(state => state.amount === null)) {
            total.textContent = '—';
            return;
        }
        const cents = [...states.values()].reduce((sum, state) => sum + BigInt(state.amount.replace('.', '')), 0n);
        total.textContent = money(`${cents / 100n}.${String(cents % 100n).padStart(2, '0')}`);
    }
    function setup(line) {
        const id = ++serial;
        const fields = [...line.querySelectorAll('[data-option-axis]')];
        for (const field of fields) for (const radio of field.querySelectorAll('input[type="radio"]')) radio.name = `selection-${id}-${field.dataset.optionAxis}`;
        const quantity = line.querySelector('[data-quantity]');
        const priceBlock = line.querySelector('[data-public-price]');
        const subtotal = line.querySelector('[data-subtotal]');
        const status = line.querySelector('[data-quote-status]');
        const variantLabel = line.querySelector('[data-variant-label]');
        const state = {amount: null, revision: 0, timer: null, pending: null};
        states.set(line, state);
        function resolve() {
            let variants = data.variants;
            for (const field of fields) {
                const axis = field.dataset.optionAxis;
                const values = [...new Set(variants.map(v => v.option_values[axis]).filter(Boolean))];
                const select = field.querySelector('select');
                const radios = [...field.querySelectorAll('input[type="radio"]')];
                const previous = select?.value ?? field.querySelector('input:checked')?.value;
                const next = values.includes(previous) ? previous : values[0];
                if (select) {
                    for (const option of select.options) option.disabled = !values.includes(option.value);
                    select.value = next ?? '';
                } else for (const radio of radios) {
                    radio.disabled = !values.includes(radio.value);
                    radio.checked = radio.value === next;
                }
                variants = variants.filter(v => v.option_values[axis] === next);
            }
            return variants.length === 1 ? variants[0] : null;
        }
        function cancel() {
            ++state.revision;
            clearTimeout(state.timer);
            state.pending?.abort();
        }
        function update() {
            cancel();
            const revision = state.revision;
            const variant = resolve();
            const count = quantity.value;
            state.amount = null;
            renderPrice(priceBlock, null);
            if (line === lines.firstElementChild) renderPrice(summary, null);
            subtotal.textContent = '—';
            variantLabel.textContent = variant?.label ?? 'Variante indisponible';
            recalculate();
            if (gallery && line === lines.firstElementChild && variant) {
                const images = [...gallery.querySelectorAll('[data-variant-image]')];
                images.sort((a,b) => Number(b.dataset.variantImage === variant.uuid) - Number(a.dataset.variantImage === variant.uuid));
                for (const image of images) gallery.append(image);
            }
            if (!variant || !/^[1-9][0-9]*$/.test(count) || Number(count) > data.max_quantity) {
                status.textContent = 'Sélectionnez une variante et une quantité entière valide.';
                return;
            }
            status.textContent = 'Actualisation du prix…';
            const current = () => revision === state.revision && states.has(line);
            async function requestQuote(attempt) {
                if (!current()) return;
                const controller = new AbortController(); state.pending = controller;
                const timeout = setTimeout(() => controller.abort(), 10000);
                let retryable = false;
                try {
                    const url = new URL(data.quote_url, location.origin);
                    if (url.origin !== location.origin) throw new Error('Invalid origin');
                    // Only the variant and quantity are ever sent.
                    url.search = '';
                    url.searchParams.set('variant', variant.uuid);
                    url.searchParams.set('quantity', count);
                    let response;
                    try {
                        response = await fetch(url, {headers: {Accept: 'application/json'}, signal: controller.signal, cache: 'no-store', credentials: 'same-origin', redirect: 'error'});
                    } catch (error) {
                        retryable = true;
                        throw error;
                    }
                    if (!response.ok) {
                        retryable = response.status === 408 || response.status === 429 || response.status >= 500;
                        throw new Error('Quote unavailable');
                    }
                    const quote = await response.json();
                    if (!current()) return;
                    if (quote.variant_uuid !== variant.uuid || String(quote.quantity) !== count || ![quote.price, quote.base_price, quote.subtotal].every(decimal) || !validPromotion(quote)) throw new Error('Invalid quote');
                    renderPrice(priceBlock, quote);
                    if (line === lines.firstElementChild) renderPrice(summary, quote);
                    subtotal.textContent = money(quote.subtotal);
                    state.amount = quote.subtotal; status.textContent = ''; recalculate();
                } catch {
                    if (!current()) return;
                    if (retryable && attempt < 3) {
                        status.textContent = 'Nouvelle tentative automatique…';
                        state.timer = setTimeout(() => requestQuote(attempt + 1), 1000 * 2 ** (attempt - 1));
                    } else {
                        status.textContent = 'Prix temporairement indisponible. Modifiez la quantité ou revenez sur cette page pour réessayer.';
                    }
                } finally {
                    clearTimeout(timeout);
                    if (state.pending === controller) state.pending = null;
                }
            }
            state.timer = setTimeout(() => requestQuote(1), 250);
        }
        state.update = update;
        for (const field of fields) field.addEventListener('change', update);
        quantity.addEventListener('input', update);
        line.querySelector('[data-remove-line]').addEventListener('click', () => {
            if (states.size <= 1) return;
            const wasFirst = line === lines.firstElementChild;
            cancel(); states.delete(line); line.remove(); recalculate();
            if (wasFirst) states.get(lines.firstElementChild)?.update();
        });
        update();
    }
    setup(first);
    add.addEventListener('click', () => {
        if (states.size >= data.max_lines) return;
        const line = template.cloneNode(true);
        // Rename radio groups before insertion to preserve existing selections.
        for (const radio of line.querySelectorAll('input[type="radio"]')) radio.name = `new-${serial + 1}-${radio.name}`;
        lines.append(line); setup(line);
    });
    // Refresh quotes on reconnect or returning to the tab; never replace the form.
    function refreshPrices() { for (const state of states.values()) state.update(); }
    window.addEventListener('online', refreshPrices);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') refreshPrices();
    });
    // Local geography only. No visitor input is serialized or sent.
    const province = root.querySelector('[data-province]');
    const municipality = root.querySelector('[data-municipality]');
    function communes() {
        municipality.replaceChildren(new Option('Sélectionner une commune', ''));
        const values = Object.hasOwn(data.municipalities, province.value) ? data.municipalities[province.value] : [];
        for (const row of values) municipality.add(new Option(row.name_fr, row.uuid));
        municipality.disabled = values.length === 0;
    }
    province.addEventListener('change', communes);
    root.querySelector('[data-contact-fields]').disabled = false;
    communes();
}
