function initializeCheckoutAddress() {
    const form = document.querySelector('[data-checkout-address]');
    if (!form || form.dataset.addressReady) return;
    const province = form.querySelector('[data-checkout-province]');
    const municipality = form.querySelector('[name="municipality_uuid"]');
    const deliveryModes = [...form.querySelectorAll('[data-delivery-mode]')];
    const homeAddress = form.querySelector('[data-home-address] textarea');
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
    };
    const updateDeliveryFields = () => {
        const home = form.querySelector('[data-delivery-mode]:checked')?.value === '1';
        if (homeAddress) {
            homeAddress.required = home;
            homeAddress.disabled = !home;
            homeAddress.closest('[data-home-address]').hidden = !home;
        }
    };
    province.addEventListener('change', updateMunicipalities);
    deliveryModes.forEach(mode => mode.addEventListener('change', updateDeliveryFields));
    updateMunicipalities();
    updateDeliveryFields();
}

document.addEventListener('DOMContentLoaded', initializeCheckoutAddress);
document.addEventListener('livewire:navigated', initializeCheckoutAddress);
