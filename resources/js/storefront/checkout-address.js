function initializeCheckoutAddress() {
    const form = document.querySelector('[data-checkout-address]');
    if (!form || form.dataset.addressReady) return;
    const province = form.querySelector('[data-checkout-province]');
    const municipality = form.querySelector('[name="municipality_uuid"]');
    const deliveryModes = [...form.querySelectorAll('[data-delivery-mode]')];
    const deliverySource = form.querySelector('[data-delivery-source]');
    const homeAddress = form.querySelector('[data-home-address] textarea');
    const pickupSelect = form.querySelector('[data-pickup-point] select');
    const carrierSelect = form.querySelector('[data-checkout-carrier]');
    const carrierField = form.querySelector('[data-checkout-carrier-field]');
    const officeOption = form.querySelector('[data-office-delivery-option]');
    if (!province || !municipality) return;
    let areas;
    try {
        areas = JSON.parse(form.dataset.municipalities);
    } catch {
        return;
    }
    form.dataset.addressReady = '1';
    const fallback = document.querySelector('[data-checkout-fallback]');
    if (fallback) fallback.hidden = true;
    const updateMunicipalities = () => {
        const previous = municipality.value;
        municipality.replaceChildren(new Option('Choisir une commune', ''));
        for (const area of areas[province.value] ?? []) {
            municipality.add(new Option(area.name_fr, area.uuid));
        }
        if ([...municipality.options].some(option => option.value === previous)) {
            municipality.value = previous;
        }
        municipality.disabled = !province.value;
        updatePickupPoints();
    };
    const updatePickupPoints = () => {
        if (!pickupSelect) return;
        const previous = pickupSelect.value;
        [...pickupSelect.options].forEach((option, index) => {
            if (index === 0) return;
            const matchesProvince = option.dataset.province === province.value;
            const matchesMunicipality = !option.dataset.municipality || option.dataset.municipality === municipality.value;
            const matchesCarrier = !carrierSelect || option.dataset.carrier === carrierSelect.value;
            option.hidden = !matchesProvince || !matchesMunicipality || !matchesCarrier;
            option.disabled = option.hidden;
        });
        if (pickupSelect.selectedOptions[0]?.disabled) pickupSelect.value = '';
        if (!pickupSelect.value && previous) {
            const matching = [...pickupSelect.options].find(option => option.value === previous && !option.disabled);
            if (matching) pickupSelect.value = previous;
        }
    };
    const updateDeliveryFields = () => {
        const shopDelivery = deliverySource?.value === 'shop';
        const officeMode = form.querySelector('[data-delivery-mode][value="2"]');
        const homeMode = form.querySelector('[data-delivery-mode][value="1"]');
        if (shopDelivery && officeMode?.checked && homeMode) homeMode.checked = true;
        if (officeMode) officeMode.disabled = shopDelivery;
        if (officeOption) officeOption.hidden = shopDelivery;
        if (carrierSelect) {
            carrierSelect.required = !shopDelivery;
            carrierSelect.disabled = shopDelivery;
            if (carrierField) carrierField.hidden = shopDelivery;
        }
        const mode = form.querySelector('[data-delivery-mode]:checked')?.value;
        const home = mode === '1';
        const office = mode === '2';
        if (homeAddress) {
            homeAddress.required = home;
            homeAddress.disabled = !home;
            homeAddress.closest('[data-home-address]').hidden = !home;
        }
        if (pickupSelect) {
            pickupSelect.required = office;
            pickupSelect.disabled = !office;
            pickupSelect.closest('[data-pickup-point]').hidden = !office;
        }
    };
    province.addEventListener('change', updateMunicipalities);
    municipality.addEventListener('change', updatePickupPoints);
    carrierSelect?.addEventListener('change', updatePickupPoints);
    deliverySource?.addEventListener('change', updateDeliveryFields);
    deliveryModes.forEach(mode => mode.addEventListener('change', updateDeliveryFields));
    updateMunicipalities();
    updateDeliveryFields();
}

document.addEventListener('DOMContentLoaded', initializeCheckoutAddress);
document.addEventListener('livewire:navigated', initializeCheckoutAddress);
