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
    const mainImage = gallery?.querySelector('[data-main-image]');
    const thumbnails = [...(gallery?.querySelectorAll('[data-gallery-thumb]') ?? [])];
    let galleryVariant = null;
    let galleryLine = null;
    function showImage(button) {
        const image = button?.querySelector('img');
        if (!mainImage || !image) return;
        mainImage.src = image.src;
        mainImage.alt = image.alt;
        for (const item of thumbnails) item.setAttribute('aria-pressed', String(item === button));
    }
    for (const button of thumbnails) {
        button.disabled = false;
        button.addEventListener('click', () => showImage(button));
    }
    function showVariantImage(line, variant) {
        if (!variant || line !== lines.firstElementChild) return;
        if (galleryLine === line && galleryVariant === variant.uuid) return;
        galleryLine = line;
        galleryVariant = variant.uuid;
        const match = thumbnails.find(button => button.dataset.variantImage === variant.uuid);
        const generic = thumbnails.find(button => !button.dataset.variantImage);
        showImage(match ?? generic ?? thumbnails[0]);
    }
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
        // A custom landing layout may omit the old price or the promotion presentation.
        // The quote and the effective price are still calculated by the same service.
        if (old) {
            old.hidden = !promo;
            old.textContent = promo ? money(quote.base_price) : '';
        }
        if (!box) return;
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
            const customTitle = title.dataset.customLineTitle;
            title.textContent = states.size === 1 ? (customTitle || 'Choix du produit') : `${customTitle || 'Sélection'} ${++number}`;
        }
        root.querySelector('[data-order-total-row]').hidden = states.size === 1;
        if ([...states.values()].some(state => state.amount === null)) {
            total.textContent = '—';
            return;
        }
        const cents = [...states.values()].reduce((sum, state) => sum + BigInt(state.amount.replace('.', '')), 0n);
        total.textContent = money(`${cents / 100n}.${String(cents % 100n).padStart(2, '0')}`);
    }
    function setup(line, preferred = null) {
        const id = ++serial;
        const fields = [...line.querySelectorAll('[data-option-axis]')];
        for (const field of fields) for (const radio of field.querySelectorAll('input[type="radio"]')) radio.name = `selection-${id}-${field.dataset.optionAxis}`;
        const quantity = line.querySelector('[data-quantity]');
        const priceBlock = line.querySelector('[data-public-price]');
        const subtotal = line.querySelector('[data-subtotal]');
        const status = line.querySelector('[data-quote-status]');
        const variantLabel = line.querySelector('[data-variant-label]');
        const stock = line.querySelector('[data-stock-status]');
        function renderStock(available, count) {
            if (!stock) return;
            stock.textContent = !Number.isSafeInteger(available) || available < 0
                ? 'Stock temporairement indisponible.'
                : available === 0 ? 'Rupture de stock'
                : available < Number(count) ? `Stock disponible : ${available} — quantité supérieure au stock.`
                : `Stock disponible : ${available}`;
        }
        const state = {amount: null, revision: 0, timer: null, pending: null};
        states.set(line, state);
        const cartButton = line.querySelector('[data-cart-add]');
        const checkoutButton = line.querySelector('[data-cart-checkout]');
        const cartMessage = line.querySelector('[data-cart-message]');
        state.adding = false;
        function syncCart() {
            if (cartButton) cartButton.disabled = state.adding || state.amount === null || !state.variant;
            if (checkoutButton) checkoutButton.disabled = state.adding || state.amount === null || !state.variant;
        }
        state.syncCart = syncCart;
        syncCart();
        async function addToCart(checkout) {
            if (state.adding || state.amount === null || !state.variant) return;
            const custom = line.querySelector('[data-customization]');
            if (custom && !custom.reportValidity()) return;
            if (!quantity.reportValidity() || !state.variant) {
                cartMessage.textContent = 'Sélectionnez une variante et une quantité valides.';
                return;
            }
            state.adding = true;
            syncCart();
            cartMessage.textContent = 'Ajout en cours…';
            let redirecting = false;
            try {
                const response = await fetch(root.dataset.cartUrl, {
                    method: 'POST', credentials: 'same-origin', redirect: 'error',
                    headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': root.dataset.cartToken},
                    body: JSON.stringify({variant_uuid: state.variant.uuid, quantity: quantity.value, customization: custom?.value ?? null}),
                });
                if (response.status === 419) {
                    cartMessage.textContent = 'Session expirée. Rechargez la page avant de réessayer.';
                } else if (!response.ok) {
                    const body = await response.json().catch(() => ({}));
                    const first = Object.values(body.errors ?? {}).flat()[0];
                    cartMessage.textContent = first || (response.status === 404
                        ? 'Ce produit ou cette variante n’est plus disponible.'
                        : response.status === 429
                            ? 'Trop de tentatives. Patientez un instant puis réessayez.'
                            : response.status >= 500
                                ? 'Le panier n’a pas pu être mis à jour. Vérifiez-le avant de réessayer.'
                                : 'Ajout impossible. Vérifiez le produit et réessayez.');
                } else {
                    cartMessage.textContent = 'Produit ajouté au panier.';
                    if (checkout) {
                        const destination = new URL(root.dataset.checkoutUrl, location.origin);
                        if (destination.origin !== location.origin) throw new Error('Invalid checkout origin');
                        location.assign(destination.href);
                        redirecting = true;
                    }
                }
            } catch {
                cartMessage.textContent = 'Résultat incertain. Vérifiez votre panier avant de réessayer.';
            } finally {
                if (!redirecting) {
                    state.adding = false;
                    syncCart();
                }
            }
        }
        cartButton?.addEventListener('click', () => addToCart(false));
        checkoutButton?.addEventListener('click', () => addToCart(true));
        const optionStatus = line.querySelector('[data-option-status]');
        function selectedValue(field) {
            return field.querySelector('select')?.value ?? field.querySelector('input:checked')?.value;
        }
        function resolve(changedField = null, preferred = null) {
            const choices = new Map(fields.map(field => [field.dataset.optionAxis, selectedValue(field)]));
            let candidates = preferred ? [preferred] : data.variants.filter(variant =>
                fields.every(field => variant.option_values[field.dataset.optionAxis] === choices.get(field.dataset.optionAxis)));
            if (!candidates.length && changedField) {
                const axis = changedField.dataset.optionAxis;
                candidates = data.variants.filter(variant => variant.option_values[axis] === choices.get(axis));
            }
            const variant = candidates[0] ?? null;
            if (!variant) {
                state.variant = null;
                optionStatus.textContent = 'Cette combinaison n’est pas disponible.';
                return null;
            }
            for (const field of fields) {
                const value = variant.option_values[field.dataset.optionAxis];
                const select = field.querySelector('select');
                if (select) select.value = value;
                else for (const radio of field.querySelectorAll('input[type="radio"]')) radio.checked = radio.value === value;
                choices.set(field.dataset.optionAxis, value);
            }
            for (const field of fields) {
                const axis = field.dataset.optionAxis;
                const available = new Set(data.variants.filter(candidate => fields.every(other =>
                    other === field || candidate.option_values[other.dataset.optionAxis] === choices.get(other.dataset.optionAxis)))
                    .map(candidate => candidate.option_values[axis]));
                const select = field.querySelector('select');
                const next = variant.option_values[axis];
                if (select) {
                    for (const option of select.options) option.disabled = !available.has(option.value);
                    select.value = next;
                } else for (const radio of field.querySelectorAll('input[type="radio"]')) {
                    radio.disabled = !available.has(radio.value);
                    radio.checked = radio.value === next;
                }
            }
            optionStatus.textContent = '';
            state.variant = variant;
            return variant;
        }
        function cancel() {
            ++state.revision;
            clearTimeout(state.timer);
            state.pending?.abort();
        }
        function update(changedField = null, preferredVariant = null) {
            cancel();
            const revision = state.revision;
            const variant = resolve(changedField, preferredVariant);
            const count = quantity.value;
            state.amount = null;
            syncCart();
            renderPrice(priceBlock, null);
            if (line === lines.firstElementChild) renderPrice(summary, null);
            subtotal.textContent = '—';
            variantLabel.textContent = variant?.label ?? 'Variante indisponible';
            recalculate();
            showVariantImage(line, variant);
            renderStock(variant?.available_stock, count);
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
                    if (stock) url.searchParams.set('availability', '1');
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
                    if (stock && (!Number.isSafeInteger(quote.available_stock) || quote.available_stock < 0)) throw new Error('Invalid stock');
                    renderStock(quote.available_stock, count);
                    renderPrice(priceBlock, quote);
                    if (line === lines.firstElementChild) renderPrice(summary, quote);
                    subtotal.textContent = money(quote.subtotal);
                    state.amount = quote.subtotal; syncCart(); status.textContent = ''; recalculate();
                } catch {
                    if (!current()) return;
                    if (retryable && attempt < 3) {
                        status.textContent = 'Nouvelle tentative automatique…';
                        state.timer = setTimeout(() => requestQuote(attempt + 1), 1000 * 2 ** (attempt - 1));
                    } else {
                        renderStock(null, count);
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
        for (const field of fields) field.addEventListener('change', () => update(field));
        quantity.addEventListener('input', () => update());
        line.querySelector('[data-remove-line]').addEventListener('click', () => {
            if (states.size <= 1) return;
            const wasFirst = line === lines.firstElementChild;
            cancel(); states.delete(line); line.remove(); recalculate();
            if (wasFirst) states.get(lines.firstElementChild)?.update();
        });
        update(null, preferred);
    }
    setup(first);
    add.addEventListener('click', () => {
        if (states.size >= data.max_lines) return;
        const line = template.cloneNode(true);
        // Rename radio groups before insertion to preserve existing selections.
        for (const radio of line.querySelectorAll('input[type="radio"]')) radio.name = `new-${serial + 1}-${radio.name}`;
        const used = new Set([...states.values()].map(state => state.variant?.uuid));
        const preferred = data.variants.find(variant => !used.has(variant.uuid)) ?? data.variants[0];
        lines.append(line);
        setup(line, preferred);
        line.querySelector('[data-quantity]').focus({preventScroll: true});
    });
    // Refresh quotes on reconnect or returning to the tab; never replace the form.
    function refreshPrices() { for (const state of states.values()) state.update(); }
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        for (const state of states.values()) { state.adding = false; state.syncCart(); }
    });
    window.addEventListener('online', refreshPrices);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') refreshPrices();
    });

}
